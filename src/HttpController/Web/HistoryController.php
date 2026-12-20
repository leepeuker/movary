<?php declare(strict_types=1);

namespace Movary\HttpController\Web;

use InvalidArgumentException;
use Movary\Domain\Movie\History\Location\MovieHistoryLocationApi;
use Movary\Domain\Movie\History\MovieHistoryApi;
use Movary\Domain\Movie\MovieApi;
use Movary\Domain\Movie\Review\MovieReviewApi;
use Movary\Domain\User\Service\Authentication;
use Movary\Domain\User\Service\CurrentWebUser;
use Movary\Domain\User\Service\UserPageAuthorizationChecker;
use Movary\Domain\User\UserApi;
use Movary\JobQueue\JobQueueApi;
use Movary\Service\PaginationElementsCalculator;
use Movary\Service\Tmdb\SyncMovie;
use Movary\Util\Json;
use Movary\ValueObject\Date;
use Movary\ValueObject\Http\Request;
use Movary\ValueObject\Http\Response;
use Movary\ValueObject\Http\StatusCode;
use Movary\ValueObject\PersonalRating;
use RuntimeException;
use Twig\Environment;

class HistoryController
{
    private const int DEFAULT_LIMIT = 24;

    public function __construct(
        private readonly Environment $twig,
        private readonly MovieHistoryApi $movieHistoryApi,
        private readonly MovieApi $movieApi,
        private readonly MovieReviewApi $movieReviewApi,
        private readonly UserApi $userApi,
        private readonly SyncMovie $tmdbMovieSyncService,
        private readonly Authentication $authenticationService,
        private readonly UserPageAuthorizationChecker $userPageAuthorizationChecker,
        private readonly PaginationElementsCalculator $paginationElementsCalculator,
        private readonly CurrentWebUser $currentWebUser,
        private readonly MovieHistoryLocationApi $locationApi,
    ) {
    }

    public function createHistoryEntry(Request $request) : Response
    {
        $currentUser = $this->currentWebUser->requireUser();

        if ($currentUser->getName() !== $request->getRouteParameters()['username']) {
            return Response::createForbidden();
        }

        $userId = $currentUser->getId();

        $requestBody = Json::decode($request->getBody());

        $movieId = (int)$request->getRouteParameters()['id'];

        $dateFormat = $requestBody['dateFormat'];
        $newWatchDate = empty($requestBody['newWatchDate']) === false ? Date::createFromStringAndFormat($requestBody['newWatchDate'], $dateFormat) : null;
        $playId = empty($requestBody['playId']) === true ? null : (int)$requestBody['playId'];
        $comment = empty($requestBody['comment']) === true ? null : (string)$requestBody['comment'];
        $position = empty($requestBody['position']) === true ? 1 : (int)$requestBody['position'];
        $locationId = empty($requestBody['locationId']) === true ? null : (int)$requestBody['locationId'];
        if ($this->isLocationOwnedByUser($locationId, $userId) === false) {
            return Response::createBadRequest('Location must belong to the user.');
        }

        $postToMastodon = $this->mapPostToMastodon($requestBody);

        if ($playId === null) {
            $this->movieApi->addPlaysForMovieOnDate($movieId, $userId, $newWatchDate, 1, $position, $comment, $locationId, $postToMastodon);
        } else {
            $play = $this->movieHistoryApi->findPlayById($playId, $userId);
            if ($play === null || $play->getMovieId() !== $movieId) {
                return Response::createNotFound();
            }

            $this->movieHistoryApi->updatePlayById($playId, $userId, $newWatchDate, $position, $comment, $locationId, $postToMastodon);
        }

        return Response::create(StatusCode::createNoContent());
    }

    public function deleteHistoryEntry(Request $request) : Response
    {
        $currentUser = $this->currentWebUser->requireUser();

        if ($currentUser->getName() !== $request->getRouteParameters()['username']) {
            return Response::createForbidden();
        }

        $userId = $currentUser->getId();

        $requestBody = Json::decode($request->getBody());

        $movieId = (int)$request->getRouteParameters()['id'];
        $playId = empty($requestBody['playId']) === true ? null : (int)$requestBody['playId'];
        if ($playId === null) {
            return Response::createNotFound();
        }

        $play = $this->movieHistoryApi->findPlayById($playId, $userId);
        if ($play === null || $play->getMovieId() !== $movieId) {
            return Response::createNotFound();
        }

        $this->movieHistoryApi->deletePlayById($playId, $userId);

        return Response::create(StatusCode::createNoContent());
    }

    public function logMovie(Request $request) : Response
    {
        $userId = $this->authenticationService->requireWebSession()->getUserId();

        $requestData = Json::decode($request->getBody());

        if (isset($requestData['watchDate'], $requestData['tmdbId'], $requestData['personalRating']) === false) {
            throw new RuntimeException('Missing parameters');
        }

        $watchDate = empty($requestData['watchDate']) === false ? Date::createFromStringAndFormat($requestData['watchDate'], $requestData['dateFormat']) : null;
        $tmdbId = (int)$requestData['tmdbId'];
        $personalRating = $requestData['personalRating'] === 0 ? null : PersonalRating::create((int)$requestData['personalRating']);
        $comment = empty($requestData['comment']) === true ? null : (string)$requestData['comment'];
        $locationId = empty($requestData['locationId']) === true ? null : (int)$requestData['locationId'];
        if ($this->isLocationOwnedByUser($locationId, $userId) === false) {
            return Response::createBadRequest('Location must belong to the user.');
        }

        $postToMastodon = $this->mapPostToMastodon($requestData);

        $movie = $this->movieApi->findByTmdbId($tmdbId);

        if ($movie === null) {
            $movie = $this->tmdbMovieSyncService->syncMovie($tmdbId);
        }

        if (isset($requestData['review']) === true && is_string($requestData['review']) === true) {
            try {
                $this->movieReviewApi->save(
                    $movie->getId(),
                    $userId,
                    $requestData['review'],
                    (bool)($requestData['reviewContainsSpoilers'] ?? false),
                );
            } catch (InvalidArgumentException $exception) {
                return Response::createBadRequest($exception->getMessage());
            }
        }

        $this->movieApi->updateUserRating($movie->getId(), $userId, $personalRating);
        $this->movieApi->addPlaysForMovieOnDate($movie->getId(), $userId, $watchDate, postToMastodon: $postToMastodon);
        $this->movieApi->updateHistoryComment($movie->getId(), $userId, $watchDate, $comment);
        $this->movieApi->updateHistoryLocation($movie->getId(), $userId, $watchDate, $locationId);

        return Response::create(StatusCode::createOk());
    }

    public function renderHistory(Request $request) : Response
    {
        $userId = $this->userApi->fetchUserByName((string)$request->getRouteParameters()['username'])->getId();
        $searchTerm = $request->getGetParameters()['s'] ?? null;
        $page = $request->getGetParameters()['p'] ?? 1;
        $limit = self::DEFAULT_LIMIT;

        $historyPaginated = $this->movieHistoryApi->fetchHistoryPaginated($userId, $limit, (int)$page, $searchTerm);
        $historyCount = $this->movieHistoryApi->fetchHistoryCount($userId, $searchTerm);

        $paginationElements = $this->paginationElementsCalculator->createPaginationElements($historyCount, $limit, (int)$page);

        return Response::create(
            StatusCode::createOk(),
            $this->twig->render('page/history.html.twig', [
                'users' => $this->userPageAuthorizationChecker->fetchAllVisibleUsernamesForCurrentVisitor(),
                'historyEntries' => $historyPaginated,
                'paginationElements' => $paginationElements,
                'searchTerm' => $searchTerm,
            ]),
        );
    }

    private function isLocationOwnedByUser(?int $locationId, int $userId) : bool
    {
        return $locationId === null || $this->locationApi->findLocationById($locationId)?->getUserId() === $userId;
    }

    private function mapPostToMastodon(array $requestData) : ?bool
    {
        return isset($requestData['postToMastodon']) === true ? (bool)$requestData['postToMastodon'] : null;
    }
}
