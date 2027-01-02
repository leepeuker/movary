<?php declare(strict_types=1);

namespace Movary\Domain\User;

use InvalidArgumentException;
use Movary\Api\Jellyfin\Dto\JellyfinAccessToken;
use Movary\Api\Jellyfin\Dto\JellyfinAuthenticationData;
use Movary\Api\Jellyfin\Dto\JellyfinUserId;
use Movary\Api\Plex\Dto\PlexAccessToken;
use Movary\Domain\User\Service\EmailVerificationPolicy;
use Movary\Domain\User\Service\PasswordPolicy;
use Movary\Domain\User\Service\Validator;
use Movary\ValueObject\DateTime;
use Movary\ValueObject\MovieTitleDisplay;
use Movary\ValueObject\Url;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class UserApi
{
    // Generated with PASSWORD_DEFAULT to match the hash settings used for new passwords.
    private const string DUMMY_PASSWORD_HASH = '$2y$12$pGNUTPT67iKtrUC13.i6Qei/knARXqXSEw88gibOEN9CI9BpPzR6q';

    public function __construct(
        private readonly UserRepository $repository,
        private readonly Validator $userValidator,
        private readonly PasswordPolicy $passwordPolicy,
        private readonly EmailVerificationPolicy $emailVerificationPolicy,
    ) {
    }

    public function createUser(
        string $email,
        string $password,
        string $name,
        bool $isAdmin,
        bool $isEnabled,
        bool $emailVerified,
    ) : void
    {
        $this->userValidator->ensureEmailIsUnique($email);
        $this->passwordPolicy->ensurePasswordIsValid($password);
        $this->userValidator->ensureNameFormatIsValid($name);
        $this->userValidator->ensureNameIsUnique($name);

        $this->repository->createUser(
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $name,
            $isAdmin,
            $isEnabled,
            $emailVerified === true ? DateTime::create() : null,
        );
    }

    public function deleteEmbyWebhookId(int $userId) : void
    {
        $this->repository->setEmbyWebhookId($userId, null);
    }

    public function deleteJellyfinAuthentication(int $userId) : void
    {
        $this->repository->deleteJellyfinAuthentication($userId);
    }

    public function deleteJellyfinWebhookId(int $userId) : void
    {
        $this->repository->setJellyfinWebhookId($userId, null);
    }

    public function deleteKodiWebhookId(int $userId) : void
    {
        $this->repository->setKodiWebhookId($userId, null);
    }

    public function deletePlexWebhookId(int $userId) : void
    {
        $this->repository->setPlexWebhookId($userId, null);
    }

    public function deleteRadarrFeedId(int $userId) : void
    {
        $this->repository->setRadarrFeedId($userId, null);
    }

    public function deleteTotpUri(int $userId) : void
    {
        $this->repository->updateTotpUri($userId, null);
    }

    public function deleteUser(int $userId) : void
    {
        $this->repository->deleteUser($userId);
    }

    public function fetchAll() : array
    {
        return $this->repository->fetchAll();
    }

    public function countUsers(?bool $isAdminFilter = null) : int
    {
        return $this->repository->countUsers($isAdminFilter);
    }

    public function fetchAllPaginated(int $limit, int $offset, ?bool $isAdminFilter = null) : array
    {
        return $this->repository->fetchAllPaginated($limit, $offset, $isAdminFilter);
    }

    public function fetchAllHavingWatchedMovieInternVisibleUsernames(int $movieId) : array
    {
        return $this->repository->fetchAllHavingWatchedMovieInternVisibleUsernames($movieId);
    }

    public function fetchAllHavingWatchedMoviePublicVisibleUsernames(int $movieId) : array
    {
        return $this->repository->fetchAllHavingWatchedMoviePublicVisibleUsernames($movieId);
    }

    public function fetchAllHavingWatchedMovieWithPersonInternVisibleUsernames(int $personId) : array
    {
        return $this->repository->fetchAllHavingWatchedMovieWithPersonInternVisibleUsernames($personId);
    }

    public function fetchAllHavingWatchedMovieWithPersonPublicVisibleUsernames(int $personId) : array
    {
        return $this->repository->fetchAllHavingWatchedMovieWithPersonPublicVisibleUsernames($personId);
    }

    public function fetchAllInternVisibleUsernames() : array
    {
        return $this->repository->fetchAllInternVisibleUsernames();
    }

    public function fetchAllPublicVisibleUsernames() : array
    {
        return $this->repository->fetchAllPublicVisibleUsernames();
    }

    public function fetchJellyfinUserId(int $userId) : JellyfinUserId
    {
        $jellyfinUserId = $this->repository->findJellyfinUserId($userId);

        if ($jellyfinUserId === null) {
            throw new RuntimeException('Missing jellyfin user id.');
        }

        return JellyfinUserId::create($jellyfinUserId);
    }

    public function fetchUser(int $userId) : UserEntity
    {
        $user = $this->repository->findUserById($userId);

        if ($user === null) {
            throw new RuntimeException('User does not exist with id : ' . $userId);
        }

        return $user;
    }

    public function fetchUserByName(string $name) : UserEntity
    {
        $user = $this->findUserByName($name);

        if ($user === null) {
            throw new RuntimeException('There is no user with name: ' . $name);
        }

        return $user;
    }

    public function findJellyfinAuthentication(int $userId) : ?JellyfinAuthenticationData
    {
        $authData = $this->repository->findJellyfinAuthenticationData($userId);

        if (isset($authData['jellyfin_access_token'], $authData['jellyfin_access_token'], $authData['jellyfin_access_token']) === false) {
            return null;
        }

        return JellyfinAuthenticationData::create(
            JellyfinAccessToken::create($authData['jellyfin_access_token']),
            JellyfinUserId::create($authData['jellyfin_user_id']),
            Url::createFromString($authData['jellyfin_server_url']),
        );
    }

    public function findJellyfinServerUrl(int $userId) : ?Url
    {
        $url = $this->repository->findJellyfinServerUrl($userId);

        return empty($url) === false ? Url::createFromString($url) : null;
    }

    public function findPlexAccessToken(int $userId) : ?PlexAccessToken
    {
        $plexAccessToken = $this->repository->findPlexAccessToken($userId);

        if ($plexAccessToken === null) {
            return null;
        }

        return PlexAccessToken::create($plexAccessToken);
    }

    public function findPlexClientId(int $userId) : ?string
    {
        return $this->repository->findPlexClientId($userId);
    }

    public function findPlexServerUrl(int $userId) : ?Url
    {
        $url = $this->repository->findPlexServerUrl($userId);

        return empty($url) === false ? Url::createFromString($url) : null;
    }

    public function findTemporaryPlexCode(int $userId) : ?string
    {
        return $this->repository->findTemporaryPlexCode($userId);
    }

    public function findTotpUri(int $userId) : ?string
    {
        return $this->repository->findTOTPUri($userId);
    }

    public function consumeTotpTimeStep(int $userId, string $totpUri, int $timeStep) : bool
    {
        return $this->repository->consumeTotpTimeStep($userId, $totpUri, $timeStep);
    }

    public function findTraktClientId(int $userId) : ?string
    {
        return $this->repository->findTraktClientId($userId);
    }

    public function findTraktUserName(int $userId) : ?string
    {
        return $this->repository->findTraktUserName($userId);
    }

    public function findUserByEmail(string $email) : ?UserEntity
    {
        return $this->repository->findUserByEmail($email);
    }

    public function findUserByPendingEmail(string $email) : ?UserEntity
    {
        return $this->repository->findUserByPendingEmail($email);
    }

    public function findUserById(int $userId) : ?UserEntity
    {
        return $this->repository->findUserById($userId);
    }

    public function findUserByName(string $name) : ?UserEntity
    {
        return $this->repository->findUserByName($name);
    }

    public function findUserIdByEmbyWebhookId(string $webhookId) : ?int
    {
        return $this->repository->findUserIdByEmbyWebhookId($webhookId);
    }

    public function findUserIdByJellyfinWebhookId(string $webhookId) : ?int
    {
        return $this->repository->findUserIdByJellyfinWebhookId($webhookId);
    }

    public function findUserIdByKodiWebhookId(mixed $webhookId) : ?int
    {
        return $this->repository->findUserIdByKodiWebhookId($webhookId);
    }

    public function findUserIdByPlexWebhookId(string $webhookId) : ?int
    {
        return $this->repository->findUserIdByPlexWebhookId($webhookId);
    }

    public function findUserIdByRadarrFeedId(string $feedId) : ?int
    {
        return $this->repository->findUserIdByRadarrFeedId($feedId);
    }

    public function hasHiddenPerson(int $userId, int $personId) : bool
    {
        return $this->repository->hasHiddenPerson($userId, $personId);
    }

    public function hasUsers() : bool
    {
        return $this->repository->getCountOfUsers() > 0;
    }

    public function isLocationsEnabled(int $userId) : bool
    {
        return $this->repository->isLocationsEnabled($userId);
    }

    public function isValidPassword(?int $userId, string $password) : bool
    {
        $passwordHash = $userId === null ? null : $this->repository->findUserById($userId)?->getPasswordHash();
        $matches = password_verify($password, $passwordHash ?? self::DUMMY_PASSWORD_HASH);

        return $passwordHash !== null && $matches;
    }

    public function regenerateEmbyWebhookId(int $userId) : string
    {
        $jellyfinWebhookId = (string)Uuid::uuid4();

        $this->repository->setEmbyWebhookId($userId, $jellyfinWebhookId);

        return $jellyfinWebhookId;
    }

    public function regenerateJellyfinWebhookId(int $userId) : string
    {
        $jellyfinWebhookId = (string)Uuid::uuid4();

        $this->repository->setJellyfinWebhookId($userId, $jellyfinWebhookId);

        return $jellyfinWebhookId;
    }

    public function regenerateKodiWebhookId(int $userId) : string
    {
        $kodiWebhookId = (string)Uuid::uuid4();

        $this->repository->setKodiWebhookId($userId, $kodiWebhookId);

        return $kodiWebhookId;
    }

    public function regeneratePlexWebhookId(int $userId) : string
    {
        $plexWebhookId = (string)Uuid::uuid4();

        $this->repository->setPlexWebhookId($userId, $plexWebhookId);

        return $plexWebhookId;
    }

    public function regenerateRadarrFeedId(int $userId) : string
    {
        $radarrFeedId = (string)Uuid::uuid4();

        $this->repository->setRadarrFeedId($userId, $radarrFeedId);

        return $radarrFeedId;
    }

    public function updateCoreAccountChangesDisabled(int $userId, bool $updateCoreAccountChangesDisabled) : void
    {
        $this->repository->updateCoreAccountChangesDisabled($userId, $updateCoreAccountChangesDisabled);
    }

    public function updateCountry(int $userId, ?string $country) : void
    {
        $this->repository->updateCountry($userId, $country);
    }

    public function updateDateFormatId(int $userId, int $dateFormat) : void
    {
        $this->repository->updateDateFormatId($userId, $dateFormat);
    }

    public function updateDisplayCharacterNames(int $userId, bool $displayCharacterNames) : void
    {
        $this->repository->updateDisplayCharacterNames($userId, $displayCharacterNames);
    }

    public function updateDisplayImdbRating(int $userId, bool $displayTmdbRating) : void
    {
        $this->repository->updateDisplayImdbRating($userId, $displayTmdbRating);
    }

    public function updateDisplayTmdbRating(int $userId, bool $displayTmdbRating) : void
    {
        $this->repository->updateDisplayTmdbRating($userId, $displayTmdbRating);
    }

    public function updateMovieTitleDisplay(int $userId, MovieTitleDisplay $movieTitleDisplay) : void
    {
        $this->repository->updateMovieTitleDisplay($userId, $movieTitleDisplay);
    }

    public function updateEmail(int $userId, string $email) : bool
    {
        $this->userValidator->ensureEmailIsUnique($email, $userId);

        if ($this->emailVerificationPolicy->isRequired() === true) {
            $user = $this->repository->findUserById($userId);
            if ($user === null) {
                throw new RuntimeException('There is no user with id: ' . $userId);
            }
            if ($user->getEmail() === $email) {
                if ($user->getPendingEmail() !== null) {
                    $this->repository->clearPendingEmail($userId);
                }

                return false;
            }
            if ($user->getPendingEmail() === $email) {
                return false;
            }

            $this->repository->updatePendingEmail($userId, $email);

            return true;
        }

        $user = $this->repository->findUserById($userId);
        if ($user !== null && $user->getEmail() === $email && $user->getPendingEmail() !== null) {
            $this->repository->clearPendingEmail($userId);

            return false;
        }

        $this->repository->updateEmail($userId, $email);

        return false;
    }

    public function cancelPendingEmailChange(int $userId) : void
    {
        $this->repository->clearPendingEmail($userId);
    }

    public function approvePendingEmailChange(int $userId) : bool
    {
        return $this->repository->approvePendingEmail($userId, DateTime::create());
    }

    public function updateEmbyScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->repository->updateEmbyScrobblerOptions($userId, $scrobbleWatches);
    }

    public function updateExtendedDashboardRows(int $userId, ?string $extendedRows) : void
    {
        if ($this->repository->findUserById($userId) === null) {
            throw new RuntimeException('There is no user with id: ' . $userId);
        }

        $this->repository->updateExtendedDashboardRows($userId, $extendedRows);
    }

    public function updateIsAdmin(int $userId, bool $isAdmin) : void
    {
        $this->repository->updateIsAdmin($userId, $isAdmin);
    }

    public function updateIsEnabled(int $userId, bool $isEnabled) : void
    {
        $this->repository->updateIsEnabledAndRevokeAuthTokens($userId, $isEnabled);
    }

    public function updateJellyfinAuthentication(int $userId, JellyfinAuthenticationData $jellyfinAuthentication) : void
    {
        $this->repository->updateJellyfinAuthentication($userId, $jellyfinAuthentication);
    }

    public function updateJellyfinScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->repository->updateJellyfinScrobblerOptions($userId, $scrobbleWatches);
    }

    public function updateJellyfinServerUrl(int $userId, ?Url $serverUrl) : void
    {
        $this->repository->updateJellyfinServerUrl($userId, $serverUrl);
    }

    public function updateJellyfinSyncEnabled(int $userId, bool $enabledSync) : void
    {
        $this->repository->updateJellyfinSyncEnabled($userId, $enabledSync);
    }

    public function updateKodiScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->repository->updateKodiScrobblerOptions($userId, $scrobbleWatches);
    }

    public function updateLocationsEnabled(int $userId, bool $locationsEnabled) : void
    {
        $this->repository->updateLocationsEnabled($userId, $locationsEnabled);
    }

    public function updateMastodonAccessToken(int $userId, ?string $mastodonAccessToken) : void
    {
        $this->repository->updateMastodonAccessToken($userId, $mastodonAccessToken);
    }

    public function updateMastodonPostAutomatic(int $userId, bool $mastodonPostAutomatic) : void
    {
        $this->repository->updateMastodonPostAutomatic($userId, $mastodonPostAutomatic);
    }

    public function updateMastodonPostEnabled(int $userId, bool $mastodonPostEnabled) : void
    {
        $this->repository->updateMastodonPostEnabled($userId, $mastodonPostEnabled);
    }

    public function updateMastodonPostVisibility(int $userId, ?string $mastodonPostVisibility) : void
    {
        $this->repository->updateMastodonPostVisibility($userId, $mastodonPostVisibility);
    }

    public function updateMastodonUsername(int $userId, ?string $mastodonUsername) : void
    {
        $this->repository->updateMastodonUsername($userId, $mastodonUsername);
    }

    public function updateName(int $userId, string $name) : void
    {
        $this->userValidator->ensureNameFormatIsValid($name);
        $this->userValidator->ensureNameIsUnique($name, $userId);

        $this->repository->updateName($userId, $name);
    }

    public function updateOrderDashboardRows(int $userId, ?string $orderRows) : void
    {
        if ($this->repository->findUserById($userId) === null) {
            throw new RuntimeException('There is no user with id: ' . $userId);
        }

        $this->repository->updateOrderDashboardRows($userId, $orderRows);
    }

    public function updatePassword(int $userId, string $newPassword) : void
    {
        $this->passwordPolicy->ensurePasswordIsValid($newPassword);

        if ($this->repository->findUserById($userId) === null) {
            throw new RuntimeException('There is no user with id: ' . $userId);
        }

        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $this->repository->updatePasswordAndRevokeAuthTokens($userId, $passwordHash);
    }

    public function updatePlexAccessToken(int $userId, ?string $plexAccessToken) : void
    {
        $this->repository->updatePlexAccessToken($userId, $plexAccessToken);
    }

    public function updatePlexAccountId(int $userId, ?string $plexAccountId) : void
    {
        $this->repository->updatePlexAccountId($userId, $plexAccountId);
    }

    public function updatePlexClientId(int $userId, ?int $plexClientId) : void
    {
        $this->repository->updatePlexClientId($userId, $plexClientId);
    }

    public function updatePlexScrobblerOptions(int $userId, bool $scrobbleWatches, bool $scrobbleRatings) : void
    {
        $this->repository->updatePlexScrobblerOptions($userId, $scrobbleWatches, $scrobbleRatings);
    }

    public function updatePlexServerUrl(int $userId, ?Url $plexServerUrl) : void
    {
        $this->repository->updatePlexServerurl($userId, $plexServerUrl);
    }

    /** @param array<string, bool|int|string|null> $preferences */
    public function updatePreferences(int $userId, array $preferences) : void
    {
        if (array_key_exists('username', $preferences) === true) {
            $username = $preferences['username'];
            if (is_string($username) === false) {
                throw new InvalidArgumentException('Username must be a string');
            }

            $this->userValidator->ensureNameFormatIsValid($username);
            $this->userValidator->ensureNameIsUnique($username, $userId);
        }

        $this->repository->updatePreferences($userId, $preferences);
    }

    public function updatePrivacyLevel(int $userId, int $privacyLevel) : void
    {
        $this->repository->updatePrivacyLevel($userId, $privacyLevel);
    }

    public function updateTemporaryPlexClientCode(int $userId, ?string $plexClientCode) : void
    {
        $this->repository->updateTemporaryPlexClientCode($userId, $plexClientCode);
    }

    public function updateTotpUri(int $userId, ?string $totpUri) : void
    {
        $this->repository->updateTotpUri($userId, $totpUri);
    }

    public function updateTraktClientId(int $userId, ?string $traktClientId) : void
    {
        $this->repository->updateTraktClientId($userId, $traktClientId);
    }

    public function updateTraktUserName(int $userId, ?string $traktUserName) : void
    {
        $this->repository->updateTraktUserName($userId, $traktUserName);
    }

    public function updateVisibleDashboardRows(int $userId, ?string $visibleRows) : void
    {
        if ($this->repository->findUserById($userId) === null) {
            throw new RuntimeException('There is no user with id: ' . $userId);
        }

        $this->repository->updateVisibleDashboardRows($userId, $visibleRows);
    }

    public function updateWatchlistAutomaticRemovalEnabled(int $userId, bool $watchlistAutomaticRemovalEnabled) : void
    {
        $this->repository->updateWatchlistAutomaticRemovalEnabled($userId, $watchlistAutomaticRemovalEnabled);
    }
}
