<?php declare(strict_types=1);

namespace Tests\Unit\Movary\Service\Tmdb;

use Movary\Domain\Movie\MovieApi;
use Movary\Domain\Movie\MovieEntity;
use Movary\JobQueue\JobEntity;
use Movary\Service\Tmdb\SyncMovie;
use Movary\Service\Tmdb\SyncMovies;
use Movary\Util\Json;
use Movary\ValueObject\DateTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(SyncMovies::class)]
class SyncMoviesTest extends TestCase
{
    public function testSyncMoviesProcessesCandidatesInOrderAndSkipsRecentlySyncedMovies() : void
    {
        $movieApi = $this->createMock(MovieApi::class);
        $movieApi
            ->expects(self::once())
            ->method('fetchTmdbSyncCandidates')
            ->with(3, [5, 6, 7], false)
            ->willReturn([
                ['id' => 7, 'tmdb_id' => 107, 'updated_at_tmdb' => null],
                ['id' => 5, 'tmdb_id' => 105, 'updated_at_tmdb' => (string)DateTime::createFromString('-2 days')],
                ['id' => 6, 'tmdb_id' => 106, 'updated_at_tmdb' => (string)DateTime::create()],
            ]);
        $syncedTmdbIds = [];
        $movie = $this->createStub(MovieEntity::class);
        $syncMovie = $this->createMock(SyncMovie::class);
        $syncMovie
            ->expects(self::exactly(2))
            ->method('syncMovie')
            ->willReturnCallback(static function (int $tmdbId) use (&$syncedTmdbIds, $movie) : MovieEntity {
                $syncedTmdbIds[] = $tmdbId;

                return $movie;
            });

        (new SyncMovies($syncMovie, $movieApi, new NullLogger()))->syncMovies(24, 3, [5, 6, 7]);

        self::assertSame([107, 105], $syncedTmdbIds);
    }

    #[DataProvider('provideJobParameters')]
    public function testExecuteJobPassesParametersToSync(?array $parameters, array $expectedParameters) : void
    {
        $subject = $this->getMockBuilder(SyncMovies::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['syncMovies'])
            ->getMock();
        $subject
            ->expects(self::once())
            ->method('syncMovies')
            ->with(
                $expectedParameters['maxAgeInHours'],
                $expectedParameters['threshold'],
                $expectedParameters['ids'],
                $expectedParameters['onlyNeverSynced'],
            );
        $job = JobEntity::createFromArray([
            'id' => 5,
            'job_type' => 'tmdb_movie_sync',
            'job_status' => 'waiting',
            'user_id' => null,
            'parameters' => $parameters === null ? null : Json::encode($parameters),
            'updated_at' => null,
            'created_at' => '2026-09-28 12:00:00',
        ]);
        $subject->executeJob($job);
    }

    public static function provideJobParameters() : array
    {
        return [
            'all options' => [[
                'movieIds' => [7, 8],
                'maxAgeInHours' => 48,
                'threshold' => 100,
                'onlyNeverSynced' => true,
            ], [
                'ids' => [7, 8],
                'maxAgeInHours' => 48,
                'threshold' => 100,
                'onlyNeverSynced' => true,
            ]],
            'legacy full-library sync' => [null, [
                'ids' => [],
                'maxAgeInHours' => null,
                'threshold' => null,
                'onlyNeverSynced' => false,
            ]],
        ];
    }
}
