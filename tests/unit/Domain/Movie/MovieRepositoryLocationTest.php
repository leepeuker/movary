<?php declare(strict_types=1);

namespace Tests\Unit\Movary\Domain\Movie;

use Doctrine\DBAL\DriverManager;
use Movary\Domain\Movie\MovieRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MovieRepository::class)]
class MovieRepositoryLocationTest extends TestCase
{
    public function testForeignLocationReferencesAreExcludedFromReads() : void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE movie (id INTEGER PRIMARY KEY, title TEXT)');
        $connection->executeStatement('CREATE TABLE location (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, is_cinema INTEGER)');
        $connection->executeStatement('CREATE TABLE movie_user_watch_dates (id INTEGER PRIMARY KEY, movie_id INTEGER, user_id INTEGER, location_id INTEGER, watched_at TEXT, position INTEGER, comment TEXT)');
        $connection->executeStatement('CREATE TABLE movie_user_rating (movie_id INTEGER, user_id INTEGER, rating INTEGER)');
        $connection->executeStatement("INSERT INTO movie VALUES (1, 'Movie')");
        $connection->executeStatement("INSERT INTO location VALUES (1, 12, 'Own cinema', 1), (2, 99, 'Private cinema', 1)");
        $connection->executeStatement("INSERT INTO movie_user_watch_dates VALUES (1, 1, 12, 1, '2026-12-01', 1, NULL), (2, 1, 12, 2, '2026-12-02', 1, NULL), (3, 1, 99, 2, '2026-12-03', 1, NULL)");
        $repository = new MovieRepository($connection);

        $export = $repository->fetchPlaysForExport(12);
        self::assertCount(2, $export);
        self::assertNull($export[0]['location_name']);
        self::assertSame('Own cinema', $export[1]['location_name']);
        self::assertSame(['Own cinema'], array_column($repository->fetchUniqueLocations(12), 'name'));
        $topLocations = $repository->fetchTopLocations(99);
        self::assertCount(1, $topLocations);
        self::assertSame(1, (int)$topLocations[0]['count_plays']);
        self::assertCount(1, $repository->fetchLastPlaysCinema(12));

        $connection->close();
    }
}
