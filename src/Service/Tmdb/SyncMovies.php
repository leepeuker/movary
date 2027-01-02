<?php declare(strict_types=1);

namespace Movary\Service\Tmdb;

use Movary\Domain\Movie\MovieApi;
use Movary\JobQueue\JobEntity;
use Movary\ValueObject\DateTime;
use Psr\Log\LoggerInterface;
use Throwable;

class SyncMovies
{
    public function __construct(
        private readonly SyncMovie $syncMovieService,
        private readonly MovieApi $movieApi,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executeJob(JobEntity $job) : void
    {
        $parameters = $job->getParameters();

        $this->syncMovies(
            $parameters['maxAgeInHours'] ?? null,
            $parameters['threshold'] ?? null,
            $parameters['movieIds'] ?? [],
            $parameters['onlyNeverSynced'] ?? false,
        );
    }

    public function syncMovies(
        ?int $maxAgeInHours = null,
        ?int $movieCountSyncThreshold = null,
        ?array $ids = [],
        bool $onlyNeverSynced = false,
    ) : void
    {
        $movies = $this->movieApi->fetchTmdbSyncCandidates($movieCountSyncThreshold, $ids, $onlyNeverSynced);

        foreach ($movies as $movie) {
            $updatedAtTmdb = $movie['updated_at_tmdb'];
            if ($maxAgeInHours !== null &&
                $updatedAtTmdb !== null &&
                $this->syncExpired(DateTime::createFromString((string)$updatedAtTmdb), $maxAgeInHours) === false) {
                continue;
            }

            $tmdbId = (int)$movie['tmdb_id'];
            try {
                $this->syncMovieService->syncMovie($tmdbId);
            } catch (Throwable $t) {
                $this->logger->warning(
                    'TMDB: Could not update movie.',
                    [
                        'exception' => $t,
                        'movieId' => (int)$movie['id'],
                        'tmdbId' => $tmdbId,
                    ],
                );
            }
        }
    }

    private function syncExpired(DateTime $updatedAtTmdb, int $maxAgeInHours) : bool
    {
        return DateTime::create()->differenceInHours($updatedAtTmdb) > $maxAgeInHours;
    }
}
