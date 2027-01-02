<?php declare(strict_types=1);

namespace Tests\Unit\Movary\HttpController\Web;

use Movary\Domain\Movie\MovieApi;
use Movary\Domain\User\Service\CurrentWebUser;
use Movary\Domain\User\Service\UserPageAuthorizationChecker;
use Movary\Domain\User\UserApi;
use Movary\Domain\User\UserEntity;
use Movary\HttpController\Web\Mapper\MoviesRequestMapper;
use Movary\HttpController\Web\MoviesController;
use Movary\Service\ListPagePreference;
use Movary\Service\PaginationElementsCalculator;
use Movary\ValueObject\Http\Request;
use Movary\ValueObject\SortOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

#[CoversClass(MoviesController::class)]
class MoviesControllerTest extends TestCase
{
    #[DataProvider('provideLocationFilterAccess')]
    public function testLocationFilterIsAvailableOnlyToTheOwnerWithLocationsEnabled(
        ?int $viewerId,
        bool $locationsEnabled,
        array $query,
        ?int $expectedLocationId,
    ) : void {
        $profile = $this->createStub(UserEntity::class);
        $profile->method('getId')->willReturn(42);
        $userApi = $this->createStub(UserApi::class);
        $userApi->method('fetchUserByName')->willReturn($profile);

        $viewer = null;
        if ($viewerId !== null) {
            $viewer = $this->createStub(UserEntity::class);
            $viewer->method('getId')->willReturn($viewerId);
            $viewer->method('hasLocationsEnabled')->willReturn($locationsEnabled);
        }
        $currentWebUser = $this->createStub(CurrentWebUser::class);
        $currentWebUser->method('findUser')->willReturn($viewer);

        $request = $this->createStub(Request::class);
        $request->method('getRouteParameters')->willReturn(['username' => 'profile']);
        $request->method('getGetParameters')->willReturn($query);
        $request->method('getCookie')->willReturn(
            '{"version":1,"pages":{"movies":{"sortBy":"title","sortOrder":"asc","filters":{"ge":"Drama","loc":"4"},"perPage":"24"}}}',
        );

        $canFilter = $expectedLocationId !== null;
        $locations = $canFilter ? [['id' => $expectedLocationId, 'name' => 'Private cinema']] : [];
        $movies = [['id' => 17]];
        $movieApi = $this->createMock(MovieApi::class);
        $movieApi
            ->expects(self::once())
            ->method('fetchUniqueWatchedMoviesPaginated')
            ->with(42, 24, 1, null, 'title', self::isInstanceOf(SortOrder::class), null, null, 'Drama', null, null, null, $expectedLocationId)
            ->willReturn($movies);
        $movieApi
            ->expects(self::once())
            ->method('fetchUniqueWatchedMoviesCount')
            ->with(42, null, null, null, 'Drama', null, null, null, $expectedLocationId)
            ->willReturn(25);
        $locationLookup = $movieApi->expects($canFilter ? self::once() : self::never())->method('fetchUniqueLocations');
        if ($canFilter === true) {
            $locationLookup->with(42)->willReturn($locations);
        }

        $template = new Environment(new FilesystemLoader(dirname(__DIR__, 4) . '/templates'));
        $twig = $this->createMock(Environment::class);
        $twig
            ->expects(self::once())
            ->method('render')
            ->willReturnCallback(static function (string $name, array $context) use ($template, $expectedLocationId, $locations, $movies) : string {
                self::assertSame('page/movies.html.twig', $name);
                self::assertSame($expectedLocationId, $context['locationId']);
                self::assertSame($locations, $context['uniqueLocations']);
                self::assertSame($movies, $context['movies']);

                return $template->render('component/modal-advanced-search-movie.html.twig', $context);
            });
        $subject = new MoviesController(
            $twig,
            $movieApi,
            $this->createStub(UserPageAuthorizationChecker::class),
            new MoviesRequestMapper($userApi, new ListPagePreference()),
            new PaginationElementsCalculator(),
            $currentWebUser,
        );

        $body = $subject->renderPage($request)->getBody();
        self::assertIsString($body);
        self::assertSame($canFilter, str_contains($body, 'id="searchLocationSelect"'));
        self::assertSame($canFilter, str_contains($body, 'Private cinema'));
    }

    /** @return iterable<string, array{?int, bool, array<string, string>, ?int}> */
    public static function provideLocationFilterAccess() : iterable
    {
        yield 'owner with saved filter' => [42, true, [], 4];
        yield 'owner with explicit filter' => [42, true, ['loc' => '5'], 5];
        yield 'owner with locations disabled' => [42, false, [], null];
        yield 'another member with saved filter' => [21, true, [], null];
        yield 'anonymous visitor with explicit filter' => [null, false, ['loc' => '5'], null];
    }
}
