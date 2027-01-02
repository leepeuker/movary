<?php declare(strict_types=1);

namespace Movary\Domain\User\Service;

use Movary\Domain\User\Exception\LoginAttemptLimitReached;
use Movary\Domain\User\UserRepository;
use Movary\Service\ServerSettings;
use Movary\ValueObject\DateTime;

class LoginAttemptLimiter
{
    public function __construct(
        private readonly UserRepository $repository,
        private readonly ServerSettings $serverSettings,
    ) {
    }

    public function reserveAttempt(string $email, ?int $userId) : int
    {
        $now = DateTime::create();
        $attemptLimit = $this->serverSettings->getLoginAttemptLimit();
        $windowInSeconds = $this->serverSettings->getLoginAttemptWindowInSeconds();
        $windowStart = $now->subSeconds($windowInSeconds);
        $subjectHash = $userId === null
            ? hash('sha256', mb_strtolower(trim($email)))
            : $this->hashAccountSubject($userId);

        $this->repository->deleteLoginAttemptsBefore($windowStart);
        // Reserve before verification so concurrent requests cannot all pass the limit check.
        $attemptId = $this->repository->createLoginAttempt($subjectHash, $now);
        $retryAfterSeconds = $this->findRetryAfterSeconds(
            $subjectHash,
            $attemptLimit,
            $now,
            $windowStart,
            $windowInSeconds,
        );

        if ($retryAfterSeconds > 0) {
            $this->repository->deleteLoginAttempt($attemptId);

            throw new LoginAttemptLimitReached($retryAfterSeconds);
        }

        return $attemptId;
    }

    public function releaseAttempt(int $attemptId) : void
    {
        $this->repository->deleteLoginAttempt($attemptId);
    }

    /**
     * @return list<array{id: int, subjectHash: string, createdAt: DateTime}>
     */
    public function fetchAttempts() : array
    {
        return $this->repository->findLoginAttempts();
    }

    public function flushAttempts() : void
    {
        $this->repository->deleteAllLoginAttempts();
    }

    public function resetAccountAttempts(int $userId) : void
    {
        $this->repository->deleteLoginAttemptsForSubject(
            $this->hashAccountSubject($userId),
        );
    }

    private function findRetryAfterSeconds(
        string $subjectHash,
        int $attemptLimit,
        DateTime $now,
        DateTime $windowStart,
        int $windowInSeconds,
    ) : int {
        $firstAttemptAboveLimit = $this->repository->findLoginAttemptAboveLimitDate(
            $subjectHash,
            $attemptLimit,
            $windowStart,
        );

        if ($firstAttemptAboveLimit === null) {
            return 0;
        }

        $retryAfterSeconds = (int)$firstAttemptAboveLimit->format('U')
            + $windowInSeconds
            - (int)$now->format('U');

        return max(1, $retryAfterSeconds);
    }

    private function hashAccountSubject(int $userId) : string
    {
        // The uppercase prefix keeps account IDs distinct from lowercased email inputs.
        return hash('sha256', 'ACCOUNT:' . $userId);
    }
}
