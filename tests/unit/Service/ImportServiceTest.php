<?php declare(strict_types=1);

namespace Tests\Unit\Movary\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Movary\Api\Tmdb\Dto\TmdbMovie;
use Movary\Api\Tmdb\TmdbApi;
use Movary\Domain\Movie\History\Location\MovieHistoryLocationApi;
use Movary\Domain\Movie\MovieApi;
use Movary\Domain\Movie\MovieEntity;
use Movary\Domain\Movie\Review\MovieReviewApi;
use Movary\Domain\Movie\Watchlist\MovieWatchlistApi;
use Movary\JobQueue\JobQueueApi;
use Movary\JobQueue\JobQueueScheduler;
use Movary\Service\CsvImportMovieException;
use Movary\Service\ImportService;
use Movary\ValueObject\Date;
use Movary\ValueObject\DateTime;
use Movary\ValueObject\JobStatus;
use Movary\ValueObject\PersonalRating;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ImportService::class)]
class ImportServiceTest extends TestCase
{
    public function testImportHistoryCreatesEachPlayWithItsOwnCommentAndLocation() : void
    {
        $importPath = tempnam(sys_get_temp_dir(), 'movary-history-import-');
        self::assertIsString($importPath);
        file_put_contents(
            $importPath,
            "title,year,tmdbId,imdbId,watchedAt,comment,location\n"
            . "Arrival,2016,329865,tt2543164,2026-10-29,First play,Cinema\n"
            . "Arrival,2016,329865,tt2543164,2026-10-29,Second play,Home\n",
        );

        $movie = $this->createStub(MovieEntity::class);
        $movie->method('getId')->willReturn(42);
        $movie->method('getUpdatedAtTmdb')->willReturn(DateTime::createFromString('2026-10-20 10:00:00'));
        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::exactly(2))->method('findByTmdbId')->with(329865)->willReturn($movie);
        $movieApi->expects(self::never())->method('updateHistoryComment');
        $movieApi->expects(self::never())->method('updateHistoryLocationByName');
        $createdPlays = [];
        $movieApi->expects(self::exactly(2))->method('createPlay')
            ->willReturnCallback(static function (int $movieId, int $userId, ?Date $watchDate, ?int $position, ?string $comment, ?int $locationId) use (&$createdPlays) : int {
                $createdPlays[] = [$movieId, $userId, (string)$watchDate, $position, $comment, $locationId];

                return count($createdPlays);
            });
        $locationApi = $this->createMock(MovieHistoryLocationApi::class);
        $locationApi->expects(self::exactly(2))->method('createOrUpdate')
            ->willReturnMap([[7, 'Cinema', 31], [7, 'Home', 32]]);

        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            new JobQueueScheduler($this->createStub(JobQueueApi::class), false),
            $this->createStub(MovieReviewApi::class),
            $locationApi,
            $this->createStub(TmdbApi::class),
        );

        try {
            $subject->importHistory(7, $importPath);
            self::assertSame([
                [42, 7, '2026-10-29', null, 'First play', 31],
                [42, 7, '2026-10-29', null, 'Second play', 32],
            ], $createdPlays);
        } finally {
            unlink($importPath);
            unset($subject);
        }
    }

    public function testImportReviewsCreatesReviewWithoutHistoryOrRating() : void
    {
        $importPath = tempnam(sys_get_temp_dir(), 'movary-review-import-');
        self::assertIsString($importPath);
        file_put_contents(
            $importPath,
            "title,year,tmdbId,imdbId,review,containsSpoilers,createdAt,updatedAt\n"
            . "Arrival,2016,329865,tt2543164,Excellent,true,2026-10-20 12:00:00,\n",
        );

        $movie = $this->createStub(MovieEntity::class);
        $movie->method('getId')->willReturn(42);
        $movie->method('getUpdatedAtTmdb')->willReturn(DateTime::createFromString('2026-10-20 10:00:00'));
        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::once())->method('findByTmdbId')->with(329865)->willReturn($movie);
        $reviewApi = $this->createMock(MovieReviewApi::class);
        $reviewApi
            ->expects(self::once())
            ->method('import')
            ->with(
                42,
                7,
                'Excellent',
                true,
                self::callback(static fn(DateTime $date) : bool => (string)$date === '2026-10-20 12:00:00'),
                null,
            );

        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            new JobQueueScheduler($this->createStub(JobQueueApi::class), false),
            $reviewApi,
            $this->createStub(MovieHistoryLocationApi::class),
            $this->createStub(TmdbApi::class),
        );

        try {
            $subject->importReviews(7, $importPath);
        } finally {
            unlink($importPath);
            unset($subject);
        }
    }

    public function testFindOrCreateMovieDoesNotScheduleTmdbSyncForSyncedMovie() : void
    {
        $movie = $this->createStub(MovieEntity::class);
        $movie->method('getUpdatedAtTmdb')->willReturn(DateTime::createFromString('2026-10-05 12:00:00'));

        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::once())->method('findByTmdbId')->with(123)->willReturn($movie);
        $movieApi->expects(self::never())->method('create');

        $jobQueueApi = $this->createMock(JobQueueApi::class);
        $jobQueueApi->expects(self::never())->method('addTmdbMovieSyncJob');
        $jobQueueScheduler = new JobQueueScheduler($jobQueueApi, false);
        $tmdbApi = $this->createMock(TmdbApi::class);
        $tmdbApi->expects(self::never())->method('fetchMovieDetails');
        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            $jobQueueScheduler,
            $this->createStub(MovieReviewApi::class),
            $this->createStub(MovieHistoryLocationApi::class),
            $tmdbApi,
        );

        self::assertSame($movie, $subject->findOrCreateMovie(123));

        unset($subject, $jobQueueScheduler);
    }

    public function testImportRatingsUsesTmdbMetadataForNewMovieAndSchedulesSync() : void
    {
        $importPath = tempnam(sys_get_temp_dir(), 'movary-rating-import-');
        self::assertIsString($importPath);
        file_put_contents($importPath, "title,tmdbId,imdbId,userRating\nCSV title,123,tt999,8\n");

        $movie = $this->createStub(MovieEntity::class);
        $movie->method('getId')->willReturn(42);
        $movie->method('getUpdatedAtTmdb')->willReturn(null);

        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::once())->method('findByTmdbId')->with(123)->willReturn(null);
        $movieApi
            ->expects(self::once())
            ->method('create')
            ->with('Movie', 123, null, null, null, null, null, null, null, null, null, null, 'tt123')
            ->willReturn($movie);
        $movieApi
            ->expects(self::once())
            ->method('updateUserRating')
            ->with(42, 7, self::equalTo(PersonalRating::create(8)));

        $details = $this->createStub(TmdbMovie::class);
        $details->method('getId')->willReturn(123);
        $details->method('getTitle')->willReturn('Movie');
        $details->method('getImdbId')->willReturn('tt123');
        $tmdbApi = $this->createMock(TmdbApi::class);
        $tmdbApi->expects(self::once())->method('fetchMovieDetails')->with(123)->willReturn($details);

        $jobQueueApi = $this->createMock(JobQueueApi::class);
        $jobQueueApi
            ->expects(self::once())
            ->method('addTmdbMovieSyncJob')
            ->with(
                self::callback(static fn(JobStatus $status) => (string)$status === 'waiting'),
                [42],
            )
            ->willReturn(1);
        $jobQueueScheduler = new JobQueueScheduler($jobQueueApi, false);
        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            $jobQueueScheduler,
            $this->createStub(MovieReviewApi::class),
            $this->createStub(MovieHistoryLocationApi::class),
            $tmdbApi,
        );

        try {
            $subject->importRatings(7, $importPath);
        } finally {
            unlink($importPath);
            unset($subject, $jobQueueScheduler);
        }
    }

    public function testImportStopsAtUnresolvedMovieAndPreservesEarlierRatings() : void
    {
        $importPath = tempnam(sys_get_temp_dir(), 'movary-rating-import-');
        self::assertIsString($importPath);
        file_put_contents(
            $importPath,
            "title,tmdbId,imdbId,userRating\nFirst,123,,8\nSecond,124,,6\nThird,125,,7\n",
        );

        $movie = $this->createStub(MovieEntity::class);
        $movie->method('getId')->willReturn(42);
        $movie->method('getUpdatedAtTmdb')->willReturn(DateTime::create());
        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::exactly(2))->method('findByTmdbId')->willReturnMap([[123, $movie], [124, null]]);
        $movieApi->expects(self::never())->method('create');
        $movieApi->expects(self::once())->method('updateUserRating')->with(42, 7, self::equalTo(PersonalRating::create(8)));
        $tmdbApi = $this->createMock(TmdbApi::class);
        $tmdbApi->expects(self::once())->method('fetchMovieDetails')->with(124)->willThrowException(new RuntimeException());
        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            new JobQueueScheduler($this->createStub(JobQueueApi::class), false),
            $this->createStub(MovieReviewApi::class),
            $this->createStub(MovieHistoryLocationApi::class),
            $tmdbApi,
        );

        $this->expectException(CsvImportMovieException::class);
        $this->expectExceptionMessage('Could not resolve the movie at CSV record 3');

        try {
            $subject->importRatings(7, $importPath);
        } finally {
            unlink($importPath);
        }
    }

    public function testFindOrCreateMoviePropagatesConflictWhenRequestedMovieWasNotCreated() : void
    {
        $details = $this->createStub(TmdbMovie::class);
        $details->method('getId')->willReturn(123);
        $details->method('getTitle')->willReturn('Movie');
        $details->method('getImdbId')->willReturn('tt123');
        $tmdbApi = $this->createMock(TmdbApi::class);
        $tmdbApi->expects(self::once())->method('fetchMovieDetails')->with(123)->willReturn($details);

        $movieApi = $this->createMock(MovieApi::class);
        $movieApi->expects(self::exactly(2))->method('findByTmdbId')->with(123)->willReturn(null);
        $movieApi
            ->expects(self::once())
            ->method('create')
            ->willThrowException($this->createStub(UniqueConstraintViolationException::class));
        $jobQueueApi = $this->createMock(JobQueueApi::class);
        $jobQueueApi->expects(self::never())->method('addTmdbMovieSyncJob');
        $jobQueueScheduler = new JobQueueScheduler($jobQueueApi, false);
        $subject = new ImportService(
            $movieApi,
            $this->createStub(MovieWatchlistApi::class),
            $jobQueueScheduler,
            $this->createStub(MovieReviewApi::class),
            $this->createStub(MovieHistoryLocationApi::class),
            $tmdbApi,
        );

        $this->expectException(UniqueConstraintViolationException::class);

        try {
            $subject->findOrCreateMovie(123);
        } finally {
            unset($subject, $jobQueueScheduler);
        }
    }
}
