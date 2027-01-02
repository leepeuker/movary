<?php

namespace Movary\Domain\User\Service;

use Movary\Domain\User\UserApi;
use OTPHP\TOTPInterface;
use RuntimeException;

class TwoFactorAuthenticationApi
{
    public function __construct(
        private readonly UserApi $userApi,
        private readonly TwoFactorAuthenticationFactory $twoFactorAuthenticationFactory,
    ) {
    }

    public function deleteTotp(int $userId) : void
    {
        $this->userApi->deleteTotpUri($userId);
    }

    public function findTotpUri(int $userId) : ?string
    {
        return $this->userApi->findTotpUri($userId);
    }

    public function updateTotpUri(int $userId, string $uri) : void
    {
        $this->userApi->updateTotpUri($userId, $uri);
    }

    public function verifyTotpUri(int $userId, string $verificationCode, ?string $uri = null) : bool
    {
        if ($this->isValidCodeFormat($verificationCode) === false) {
            return false;
        }

        if ($uri === null) {
            $uri = $this->userApi->findTotpUri($userId);
        }

        if ($uri === null) {
            throw new RuntimeException('Could not find totp uri for user with id: ' . $userId);
        }

        $totp = $this->twoFactorAuthenticationFactory->createOtpFromProvisioningUri($uri);

        return $totp instanceof TOTPInterface && $totp->verify($verificationCode);
    }

    public function verifyAndConsumeTotp(int $userId, string $verificationCode, string $uri) : bool
    {
        if ($this->isValidCodeFormat($verificationCode) === false) {
            return false;
        }

        $totp = $this->twoFactorAuthenticationFactory->createOtpFromProvisioningUri($uri);
        $timestamp = time();
        if ($totp instanceof TOTPInterface === false ||
            $timestamp < $totp->getEpoch() ||
            $totp->verify($verificationCode, $timestamp) === false) {
            return false;
        }

        $timeStep = intdiv($timestamp - $totp->getEpoch(), $totp->getPeriod());

        return $this->userApi->consumeTotpTimeStep($userId, $uri, $timeStep);
    }

    /**
     * @phpstan-assert-if-true non-empty-string $code
     * @psalm-assert-if-true non-empty-string $code
     */
    private function isValidCodeFormat(string $code) : bool
    {
        return preg_match('/^[0-9]{6}$/D', $code) === 1;
    }
}
