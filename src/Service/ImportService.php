<?php declare(strict_types=1);

namespace Movary\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use League\Csv\Reader;
use Movary\Api\Tmdb\TmdbApi;
use Movary\Domain\Movie\History\Location\MovieHistoryLocationApi;
use Movary\Domain\Movie\MovieApi;
use Movary\Domain\Movie\MovieEntity;
use Movary\Domain\Movie\Review\MovieReviewApi;
use Movary\Domain\Movie\Watchlist\MovieWatchlistApi;
use Movary\JobQueue\JobQueueScheduler;
use Movary\ValueObject\Date;
use Movary\ValueObject\DateTime;
use Movary\ValueObject\PersonalRating;
use RuntimeException;
use Throwable;

class ImportService
{
    public function __construct(
        private readonly MovieApi $movieApi,
        private readonly MovieWatchlistApi $watchlistApi,
        private readonly JobQueueScheduler $jobQueueScheduler,
        private readonly MovieReviewApi $reviewApi,
        private readonly MovieHistoryLocationApi $locationApi,
        private readonly TmdbApi $tmdbApi,
    ) {
    }

    public function findOrCreateMovie(int $tmdbId) : MovieEntity
    {
        $movie = $this->movieApi->findByTmdbId($tmdbId);

        if ($movie === null) {
            $movie = $this->createMovieFromTmdb($tmdbId);
        }

        if ($movie->getUpdatedAtTmdb() === null) {
            $this->jobQueueScheduler->storeMovieIdForTmdbSyncJob($movie->getId());
        }

        return $movie;
    }

    private function createMovieFromTmdb(int $tmdbId) : MovieEntity
    {
        $details = $this->tmdbApi->fetchMovieDetails($tmdbId);
        if ($details->getId() !== $tmdbId) {
            throw new RuntimeException('TMDB returned a different movie ID');
        }

        try {
            return $this->movieApi->create(
                title: $details->getTitle(),
                tmdbId: $tmdbId,
                imdbId: $details->getImdbId(),
            );
        } catch (UniqueConstraintViolationException $e) {
            // Another import may have created this movie after our lookup.
            return $this->movieApi->findByTmdbId($tmdbId) ?? throw $e;
        }
    }

    private function resolveCsvMovie(string $input, int $recordNumber) : MovieEntity
    {
        $tmdbId = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tmdbId === false) {
            throw new CsvImportMovieException($recordNumber);
        }

        try {
            return $this->findOrCreateMovie($tmdbId);
        } catch (Throwable $e) {
            throw new CsvImportMovieException($recordNumber, $e);
        }
    }

    public function importHistory(int $userId, string $importCsvPath) : void
    {
        $csv = Reader::from($importCsvPath, 'r');
        $csv->setHeaderOffset(0);

        foreach ($csv->getRecords() as $offset => $record) {
            if (isset($record['tmdbId'], $record['imdbId'], $record['title']) === false || array_key_exists('watchedAt', $record) === false) {
                throw new RuntimeException('Import csv is missing data');
            }

            $watchDate = empty($record['watchedAt']) === false ? Date::createFromString($record['watchedAt']) : null;

            $movie = $this->resolveCsvMovie((string)$record['tmdbId'], (int)$offset + 1);

            $locationId = empty($record['location']) === false ? $this->locationApi->createOrUpdate($userId, $record['location']) : null;
            $comment = empty($record['comment']) === false ? $record['comment'] : null;

            $this->movieApi->createPlay($movie->getId(), $userId, $watchDate, null, $comment, $locationId);
        }
    }

    public function importRatings(int $userId, string $importCsvPath) : void
    {
        $csv = Reader::from($importCsvPath, 'r');
        $csv->setHeaderOffset(0);

        foreach ($csv->getRecords() as $offset => $record) {
            if (isset($record['tmdbId'], $record['imdbId'], $record['title'], $record['userRating']) === false) {
                throw new RuntimeException('Import csv is missing data');
            }

            $movie = $this->resolveCsvMovie((string)$record['tmdbId'], (int)$offset + 1);

            $this->movieApi->updateUserRating($movie->getId(), $userId, PersonalRating::create((int)$record['userRating']));
        }
    }

    public function importReviews(int $userId, string $importCsvPath) : void
    {
        $csv = Reader::from($importCsvPath, 'r');
        $csv->setHeaderOffset(0);

        foreach ($csv->getRecords() as $offset => $record) {
            $requiredColumns = [
                'title',
                'tmdbId',
                'imdbId',
                'review',
                'containsSpoilers',
                'createdAt',
                'updatedAt',
            ];
            if (array_diff($requiredColumns, array_keys($record)) !== []) {
                throw new RuntimeException('Import csv is missing data');
            }

            $containsSpoilers = filter_var(
                $record['containsSpoilers'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );
            if ($containsSpoilers === null) {
                throw new RuntimeException('Import csv contains an invalid spoiler value');
            }

            $movie = $this->resolveCsvMovie((string)$record['tmdbId'], (int)$offset + 1);

            $this->reviewApi->import(
                $movie->getId(),
                $userId,
                (string)$record['review'],
                $containsSpoilers,
                DateTime::createFromString((string)$record['createdAt']),
                $record['updatedAt'] === '' ? null : DateTime::createFromString((string)$record['updatedAt']),
            );
        }
    }

    public function importWatchlist(int $userId, string $importCsvPath) : void
    {
        $csv = Reader::from($importCsvPath, 'r');
        $csv->setHeaderOffset(0);

        foreach ($csv->getRecords() as $offset => $record) {
            if (isset($record['title'], $record['tmdbId'], $record['imdbId'], $record['addedAt']) === false) {
                throw new RuntimeException('Import csv is missing data');
            }

            $movie = $this->resolveCsvMovie((string)$record['tmdbId'], (int)$offset + 1);

            $this->watchlistApi->addMovieToWatchlist($userId, $movie->getId(), DateTime::createFromString((string)$record['addedAt']));
        }
    }
}
