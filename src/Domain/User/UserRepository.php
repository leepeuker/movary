<?php declare(strict_types=1);

namespace Movary\Domain\User;

use Doctrine\DBAL\Connection;
use Movary\Api\Jellyfin\Dto\JellyfinAuthenticationData;
use Movary\ValueObject\DateTime;
use Movary\ValueObject\MovieTitleDisplay;
use Movary\ValueObject\Url;
use RuntimeException;

class UserRepository
{
    private const array PREFERENCE_COLUMNS = [
        'username' => 'name',
        'privacyLevel' => 'privacy_level',
        'dateFormatId' => 'date_format_id',
        'movieTitleDisplay' => 'movie_title_display',
        'country' => 'country',
        'watchlistAutomaticRemovalEnabled' => 'watchlist_automatic_removal_enabled',
        'displayCharacterNames' => 'display_character_names',
        'displayTmdbRatings' => 'display_tmdb_rating',
        'displayImdbRatings' => 'display_imdb_rating',
    ];

    public function __construct(private readonly Connection $dbConnection)
    {
    }

    public function createAuthToken(int $userId, string $token, string $deviceName, string $userAgent, DateTime $expirationDate) : void
    {
        $this->dbConnection->insert(
            'user_auth_token',
            [
                'user_id' => $userId,
                'token' => $token,
                'expiration_date' => (string)$expirationDate,
                'device_name' => $deviceName,
                'user_agent' => $userAgent,
                'created_at' => (string)DateTime::create(),
            ],
        );
    }

    public function createLoginAttempt(string $subjectHash, DateTime $createdAt) : int
    {
        $this->dbConnection->insert(
            'user_login_attempt',
            [
                'subject_hash' => $subjectHash,
                'created_at' => (string)$createdAt,
            ],
        );

        return (int)$this->dbConnection->lastInsertId();
    }

    public function updateLastLoginAt(int $userId, DateTime $lastLoginAt) : void
    {
        $this->dbConnection->update(
            'user',
            ['last_login_at' => (string)$lastLoginAt],
            ['id' => $userId],
        );
    }

    public function createPersonalApiToken(
        int $userId,
        string $name,
        string $tokenHash,
        string $tokenPrefix,
        DateTime $createdAt,
        ?DateTime $expiresAt,
    ) : void {
        $this->dbConnection->insert(
            'user_api_token',
            [
                'user_id' => $userId,
                'name' => $name,
                'token_hash' => $tokenHash,
                'token_prefix' => $tokenPrefix,
                'created_at' => (string)$createdAt,
                'last_used_at' => null,
                'expires_at' => $expiresAt === null ? null : (string)$expiresAt,
            ],
        );
    }

    public function deleteLoginAttemptsBefore(DateTime $date) : void
    {
        $this->dbConnection->executeStatement(
            'DELETE FROM `user_login_attempt` WHERE `created_at` < ?',
            [(string)$date],
        );
    }

    public function deleteLoginAttempt(int $id) : void
    {
        $this->dbConnection->delete('user_login_attempt', ['id' => $id]);
    }

    public function deleteLoginAttemptsForSubject(string $subjectHash) : void
    {
        $this->dbConnection->delete('user_login_attempt', ['subject_hash' => $subjectHash]);
    }

    public function findLoginAttemptAboveLimitDate(
        string $subjectHash,
        int $attemptLimit,
        DateTime $windowStart,
    ) : ?DateTime {
        $createdAt = $this->dbConnection->fetchOne(
            'SELECT `created_at` FROM `user_login_attempt` '
            . 'WHERE `subject_hash` = ? AND `created_at` >= ? '
            . 'ORDER BY `created_at` DESC LIMIT ' . $attemptLimit . ', 1',
            [$subjectHash, (string)$windowStart],
        );

        if ($createdAt === false) {
            return null;
        }

        return DateTime::createFromString($createdAt);
    }

    /**
     * @return list<array{id: int, subjectHash: string, createdAt: DateTime}>
     */
    public function findLoginAttempts() : array
    {
        $loginAttempts = $this->dbConnection->fetchAllAssociative(
            'SELECT `id`, `subject_hash`, `created_at` FROM `user_login_attempt` ORDER BY `created_at` DESC',
        );

        return array_map(
            static fn(array $loginAttempt) : array => [
                'id' => (int)$loginAttempt['id'],
                'subjectHash' => (string)$loginAttempt['subject_hash'],
                'createdAt' => DateTime::createFromString((string)$loginAttempt['created_at']),
            ],
            $loginAttempts,
        );
    }

    public function deleteAllLoginAttempts() : void
    {
        $this->dbConnection->executeStatement('DELETE FROM `user_login_attempt`');
    }

    public function replacePasswordResetToken(int $userId, string $tokenHash, DateTime $expirationDate) : void
    {
        $createdAt = DateTime::create();

        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $tokenHash, $expirationDate, $createdAt) : void {
                $connection->delete('user_password_reset_token', ['user_id' => $userId]);
                $connection->insert(
                    'user_password_reset_token',
                    [
                        'user_id' => $userId,
                        'token_hash' => $tokenHash,
                        'expiration_date' => (string)$expirationDate,
                        'created_at' => (string)$createdAt,
                    ],
                );
            },
        );
    }

    public function replaceEmailVerificationToken(
        int $userId,
        string $email,
        string $tokenHash,
        DateTime $expirationDate,
    ) : void {
        $createdAt = DateTime::create();

        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $email, $tokenHash, $expirationDate, $createdAt) : void {
                $connection->delete('user_email_verification_token', ['user_id' => $userId]);
                $connection->insert(
                    'user_email_verification_token',
                    [
                        'user_id' => $userId,
                        'email' => $email,
                        'token_hash' => $tokenHash,
                        'expiration_date' => (string)$expirationDate,
                        'created_at' => (string)$createdAt,
                    ],
                );
            },
        );
    }

    public function verifyEmailWithToken(string $tokenHash, DateTime $currentDate) : bool
    {
        return $this->dbConnection->transactional(
            static function (Connection $connection) use ($tokenHash, $currentDate) : bool {
                $tokenData = $connection->fetchAssociative(
                    'SELECT token.`user_id`, token.`email`, token.`expiration_date`, '
                    . 'users.`email` AS `current_email`, users.`pending_email` '
                    . 'FROM `user_email_verification_token` token '
                    . 'JOIN `user` users ON users.`id` = token.`user_id` '
                    . 'WHERE token.`token_hash` = ?',
                    [$tokenHash],
                );

                if ($tokenData === false) {
                    return false;
                }

                $pendingEmail = $tokenData['pending_email'];
                $verifiesPendingEmail = $pendingEmail !== null && $tokenData['email'] === $pendingEmail;
                $verifiesCurrentEmail = $pendingEmail === null && $tokenData['email'] === $tokenData['current_email'];
                if (($verifiesPendingEmail === false && $verifiesCurrentEmail === false)
                    || DateTime::createFromString($tokenData['expiration_date'])->isAfter($currentDate) === false
                ) {
                    $connection->delete('user_email_verification_token', ['token_hash' => $tokenHash]);

                    return false;
                }

                $userId = (int)$tokenData['user_id'];
                if ($verifiesPendingEmail === true) {
                    $conflictingUserId = $connection->fetchOne(
                        'SELECT `id` FROM `user` WHERE `email` = ? AND `id` != ?',
                        [$tokenData['email'], $userId],
                    );
                    if ($conflictingUserId !== false) {
                        $connection->delete('user_email_verification_token', ['token_hash' => $tokenHash]);

                        return false;
                    }
                }

                $deletedTokenCount = $connection->delete(
                    'user_email_verification_token',
                    ['token_hash' => $tokenHash],
                );
                if ($deletedTokenCount !== 1) {
                    return false;
                }

                if ($verifiesPendingEmail === false) {
                    return $connection->update(
                        'user',
                        ['email_verified_at' => (string)$currentDate],
                        ['id' => $userId, 'email' => $tokenData['email']],
                    ) === 1;
                }

                $updatedUserCount = $connection->update(
                    'user',
                    [
                        'email' => $tokenData['email'],
                        'pending_email' => null,
                        'email_verified_at' => (string)$currentDate,
                    ],
                    ['id' => $userId, 'pending_email' => $tokenData['email']],
                );
                if ($updatedUserCount !== 1) {
                    return false;
                }

                $connection->delete('user_password_reset_token', ['user_id' => $userId]);
                $connection->delete('user_auth_token', ['user_id' => $userId]);
                $connection->delete('user_api_token', ['user_id' => $userId]);

                return true;
            },
        );
    }

    public function approvePendingEmail(int $userId, DateTime $currentDate) : bool
    {
        return $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $currentDate) : bool {
                $pendingEmail = $connection->fetchOne(
                    'SELECT `pending_email` FROM `user` WHERE `id` = ?',
                    [$userId],
                );
                if ($pendingEmail === false || $pendingEmail === null) {
                    return false;
                }

                $conflictingUserId = $connection->fetchOne(
                    'SELECT `id` FROM `user` WHERE `email` = ? AND `id` != ?',
                    [$pendingEmail, $userId],
                );
                if ($conflictingUserId !== false) {
                    return false;
                }

                $updatedUserCount = $connection->update(
                    'user',
                    [
                        'email' => $pendingEmail,
                        'pending_email' => null,
                        'email_verified_at' => (string)$currentDate,
                    ],
                    ['id' => $userId, 'pending_email' => $pendingEmail],
                );
                if ($updatedUserCount !== 1) {
                    return false;
                }

                $connection->delete('user_email_verification_token', ['user_id' => $userId]);
                $connection->delete('user_password_reset_token', ['user_id' => $userId]);
                $connection->delete('user_auth_token', ['user_id' => $userId]);
                $connection->delete('user_api_token', ['user_id' => $userId]);

                return true;
            },
        );
    }

    public function resetPasswordWithToken(
        string $tokenHash,
        string $passwordHash,
        DateTime $currentDate,
    ) : bool {
        return $this->dbConnection->transactional(
            static function (Connection $connection) use ($tokenHash, $passwordHash, $currentDate) : bool {
                $tokenData = $connection->fetchAssociative(
                    'SELECT reset_token.`user_id`, reset_token.`expiration_date`, u.`core_account_changes_disabled` '
                    . 'FROM `user_password_reset_token` reset_token '
                    . 'JOIN `user` u ON u.`id` = reset_token.`user_id` '
                    . 'WHERE reset_token.`token_hash` = ?',
                    [$tokenHash],
                );

                if ($tokenData === false) {
                    return false;
                }

                if ((bool)$tokenData['core_account_changes_disabled'] === true) {
                    $connection->delete('user_password_reset_token', ['token_hash' => $tokenHash]);

                    return false;
                }

                if (DateTime::createFromString($tokenData['expiration_date'])->isAfter($currentDate) === false) {
                    $connection->delete('user_password_reset_token', ['token_hash' => $tokenHash]);

                    return false;
                }

                $userId = (int)$tokenData['user_id'];
                $deletedTokenCount = $connection->delete(
                    'user_password_reset_token',
                    ['token_hash' => $tokenHash],
                );
                if ($deletedTokenCount !== 1) {
                    return false;
                }

                $connection->update('user', ['password' => $passwordHash], ['id' => $userId]);
                $connection->delete('user_password_reset_token', ['user_id' => $userId]);
                $connection->delete('user_auth_token', ['user_id' => $userId]);
                $connection->delete('user_api_token', ['user_id' => $userId]);

                return true;
            },
        );
    }

    public function createUser(
        string $email,
        string $passwordHash,
        string $name,
        bool $isAdmin,
        bool $isEnabled,
        ?DateTime $emailVerifiedAt,
    ) : void
    {
        $this->dbConnection->insert(
            'user',
            [
                'email' => $email,
                'email_verified_at' => $emailVerifiedAt === null ? null : (string)$emailVerifiedAt,
                'password' => $passwordHash,
                'is_admin' => (int)$isAdmin,
                'is_enabled' => (int)$isEnabled,
                'name' => $name,
                'created_at' => (string)DateTime::create(),
            ],
        );
    }

    public function deleteAllPersonalApiTokens(int $userId) : void
    {
        $this->dbConnection->delete('user_api_token', ['user_id' => $userId]);
    }

    public function deletePersonalApiToken(int $userId, int $tokenId) : void
    {
        $this->dbConnection->delete('user_api_token', ['id' => $tokenId, 'user_id' => $userId]);
    }

    public function deleteAuthToken(string $token) : void
    {
        $this->dbConnection->delete(
            'user_auth_token',
            [
                'token' => $token,
            ],
        );
    }

    public function deleteAllPasswordResetTokens() : void
    {
        $this->dbConnection->executeStatement('DELETE FROM `user_password_reset_token`');
    }

    public function deleteEmailVerificationToken(string $tokenHash) : void
    {
        $this->dbConnection->delete('user_email_verification_token', ['token_hash' => $tokenHash]);
    }

    public function deleteEmailVerificationTokenForUser(int $userId) : void
    {
        $this->dbConnection->delete('user_email_verification_token', ['user_id' => $userId]);
    }

    public function deletePasswordResetToken(string $tokenHash) : void
    {
        $this->dbConnection->delete('user_password_reset_token', ['token_hash' => $tokenHash]);
    }

    public function deletePasswordResetTokenForUser(int $userId) : void
    {
        $this->dbConnection->delete('user_password_reset_token', ['user_id' => $userId]);
    }

    public function deleteJellyfinAuthentication(int $userId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_access_token' => null,
                'jellyfin_user_id' => null,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function deleteUser(int $userId) : void
    {
        $this->dbConnection->delete('user', ['id' => $userId]);
    }

    public function fetchAll() : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT id, name, email, pending_email as pendingEmail, '
            . 'is_admin as isAdmin, is_enabled as isEnabled FROM `user` ORDER BY id',
        );
    }

    public function countUsers(?bool $isAdminFilter = null) : int
    {
        [$whereQuery, $parameters] = $this->createUserFilter($isAdminFilter);

        return (int)$this->dbConnection->fetchOne("SELECT COUNT(*) FROM `user`$whereQuery", $parameters);
    }

    public function countPersonalApiTokens(int $userId) : int
    {
        return (int)$this->dbConnection->fetchOne(
            'SELECT COUNT(*) FROM `user_api_token` WHERE `user_id` = ?',
            [$userId],
        );
    }

    public function fetchAllPaginated(int $limit, int $offset, ?bool $isAdminFilter = null) : array
    {
        [$whereQuery, $parameters] = $this->createUserFilter($isAdminFilter);

        return $this->dbConnection->fetchAllAssociative(
            "SELECT id, name, email, pending_email as pendingEmail, is_admin as isAdmin, is_enabled as isEnabled,
                last_login_at as lastLoginAt
            FROM `user`
            $whereQuery
            ORDER BY id
            LIMIT $limit OFFSET $offset",
            $parameters,
        );
    }

    /**
     * @return array{string, list<int>}
     */
    private function createUserFilter(?bool $isAdminFilter) : array
    {
        if ($isAdminFilter === null) {
            return ['', []];
        }

        return [' WHERE is_admin = ?', [(int)$isAdminFilter]];
    }

    /**
     * @return array<array{userId: int, name: string, email: string, expirationDate: DateTime, createdAt: DateTime}>
     */
    public function fetchPendingPasswordResetTokens(
        DateTime $currentDate,
        ?int $limit = null,
        int $offset = 0,
    ) : array {
        $paginationQuery = $limit === null ? '' : " LIMIT $limit OFFSET $offset";
        $rows = $this->dbConnection->fetchAllAssociative(
            'SELECT reset_token.`user_id`, u.`name`, u.`email`, reset_token.`expiration_date`, reset_token.`created_at` '
            . 'FROM `user_password_reset_token` reset_token '
            . 'JOIN `user` u ON u.`id` = reset_token.`user_id` '
            . 'WHERE reset_token.`expiration_date` > ? '
            . 'ORDER BY reset_token.`created_at` DESC'
            . $paginationQuery,
            [(string)$currentDate],
        );

        return array_map(
            static fn(array $row) : array => [
                'userId' => (int)$row['user_id'],
                'name' => $row['name'],
                'email' => $row['email'],
                'expirationDate' => DateTime::createFromString($row['expiration_date']),
                'createdAt' => DateTime::createFromString($row['created_at']),
            ],
            $rows,
        );
    }

    public function countPendingPasswordResetTokens(DateTime $currentDate) : int
    {
        return (int)$this->dbConnection->fetchOne(
            'SELECT COUNT(*) FROM `user_password_reset_token` WHERE `expiration_date` > ?',
            [(string)$currentDate],
        );
    }

    public function fetchAllHavingWatchedMovieInternVisibleUsernames(int $movieId) : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name 
            FROM `user` 
            JOIN movie_user_watch_dates muwd ON user.id = muwd.user_id AND user.privacy_level >= 1
            WHERE movie_id = ?
            ORDER BY name',
            [$movieId],
        );
    }

    public function fetchAllHavingWatchedMoviePublicVisibleUsernames(int $movieId) : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name 
            FROM `user` 
            JOIN movie_user_watch_dates muwd ON user.id = muwd.user_id AND user.privacy_level >= 2
            WHERE movie_id = ?
            ORDER BY name',
            [$movieId],
        );
    }

    public function fetchAllHavingWatchedMovieWithPerson(int $personId) : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name
            FROM `user` 
            JOIN movie_user_watch_dates muwd ON user.id = muwd.user_id 
            JOIN movie_cast mc ON muwd.movie_id = mc.movie_id 
            WHERE person_id = ?
            ORDER BY name',
            [$personId],
        );
    }

    public function fetchAllHavingWatchedMovieWithPersonInternVisibleUsernames(int $personId) : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name
            FROM `user` 
            JOIN movie_user_watch_dates muwd ON user.id = muwd.user_id 
            JOIN movie_cast mc ON muwd.movie_id = mc.movie_id AND user.privacy_level >= 1
            WHERE person_id = ?
            ORDER BY name',
            [$personId],
        );
    }

    public function fetchAllHavingWatchedMovieWithPersonPublicVisibleUsernames(int $personId) : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name
            FROM `user` 
            JOIN movie_user_watch_dates muwd ON user.id = muwd.user_id 
            JOIN movie_cast mc ON muwd.movie_id = mc.movie_id AND user.privacy_level >= 2
            WHERE person_id = ?
            ORDER BY name',
            [$personId],
        );
    }

    public function fetchAllInternVisibleUsernames() : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name
            FROM `user` 
            WHERE privacy_level >= 1
            ORDER BY name',
        );
    }

    public function fetchAllPublicVisibleUsernames() : array
    {
        return $this->dbConnection->fetchAllAssociative(
            'SELECT DISTINCT user.name
            FROM `user` 
            WHERE privacy_level >= 2
            ORDER BY name',
        );
    }

    public function findAuthTokenExpirationDate(string $token) : ?DateTime
    {
        $expirationDate = $this->dbConnection->fetchOne('SELECT `expiration_date` FROM `user_auth_token` WHERE `token` = ?', [$token]);

        if ($expirationDate === false) {
            return null;
        }

        return DateTime::createFromString($expirationDate);
    }

    /**
     * @return array{userId: int, expirationDate: DateTime}|null
     */
    public function findAuthTokenData(string $token, bool $emailVerificationRequired = false) : ?array
    {
        $data = $this->dbConnection->fetchAssociative(
            'SELECT tokens.`user_id`, tokens.`expiration_date` '
            . 'FROM `user_auth_token` tokens '
            . 'JOIN `user` users ON users.`id` = tokens.`user_id` '
            . 'WHERE tokens.`token` = ? AND users.`is_enabled` = 1'
            . ($emailVerificationRequired === true ? ' AND users.`email_verified_at` IS NOT NULL' : ''),
            [$token],
        );

        if ($data === false) {
            return null;
        }

        return [
            'userId' => (int)$data['user_id'],
            'expirationDate' => DateTime::createFromString($data['expiration_date']),
        ];
    }

    public function findPasswordResetTokenCreationDate(int $userId) : ?DateTime
    {
        $createdAt = $this->dbConnection->fetchOne(
            'SELECT `created_at` FROM `user_password_reset_token` WHERE `user_id` = ?',
            [$userId],
        );

        return $createdAt === false ? null : DateTime::createFromString($createdAt);
    }

    public function findEmailVerificationTokenCreationDate(int $userId) : ?DateTime
    {
        $createdAt = $this->dbConnection->fetchOne(
            'SELECT `created_at` FROM `user_email_verification_token` WHERE `user_id` = ?',
            [$userId],
        );

        return $createdAt === false ? null : DateTime::createFromString($createdAt);
    }

    /**
     * @return array{userId: int, email: string, currentEmail: string, pendingEmail: ?string, expirationDate: DateTime}|null
     */
    public function findEmailVerificationTokenData(string $tokenHash) : ?array
    {
        $data = $this->dbConnection->fetchAssociative(
            'SELECT token.`user_id`, token.`email`, token.`expiration_date`, '
            . 'users.`email` AS `current_email`, users.`pending_email` '
            . 'FROM `user_email_verification_token` token '
            . 'JOIN `user` users ON users.`id` = token.`user_id` '
            . 'WHERE token.`token_hash` = ?',
            [$tokenHash],
        );

        if ($data === false) {
            return null;
        }

        return [
            'userId' => (int)$data['user_id'],
            'email' => (string)$data['email'],
            'currentEmail' => (string)$data['current_email'],
            'pendingEmail' => $data['pending_email'] === null ? null : (string)$data['pending_email'],
            'expirationDate' => DateTime::createFromString((string)$data['expiration_date']),
        ];
    }

    /**
     * @return array{userId: int, expirationDate: DateTime, createdAt: DateTime}|null
     */
    public function findPasswordResetTokenData(string $tokenHash) : ?array
    {
        $data = $this->dbConnection->fetchAssociative(
            'SELECT `user_id`, `expiration_date`, `created_at` FROM `user_password_reset_token` WHERE `token_hash` = ?',
            [$tokenHash],
        );

        if ($data === false) {
            return null;
        }

        return [
            'userId' => (int)$data['user_id'],
            'expirationDate' => DateTime::createFromString($data['expiration_date']),
            'createdAt' => DateTime::createFromString($data['created_at']),
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     name: string,
     *     tokenPrefix: string,
     *     createdAt: DateTime,
     *     lastUsedAt: null|DateTime,
     *     expiresAt: null|DateTime
     * }>
     */
    public function fetchPersonalApiTokensPaginated(int $userId, int $limit, int $offset) : array
    {
        $tokens = $this->dbConnection->fetchAllAssociative(
            'SELECT `id`, `name`, `token_prefix`, `created_at`, `last_used_at`, `expires_at` '
            . 'FROM `user_api_token` WHERE `user_id` = ? ORDER BY `created_at` DESC, `id` DESC '
            . 'LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$userId],
        );

        return array_map(
            static fn(array $token) : array => [
                'id' => (int)$token['id'],
                'name' => (string)$token['name'],
                'tokenPrefix' => (string)$token['token_prefix'],
                'createdAt' => DateTime::createFromString((string)$token['created_at']),
                'lastUsedAt' => $token['last_used_at'] === null
                    ? null
                    : DateTime::createFromString((string)$token['last_used_at']),
                'expiresAt' => $token['expires_at'] === null
                    ? null
                    : DateTime::createFromString((string)$token['expires_at']),
            ],
            $tokens,
        );
    }

    /**
     * @return null|array{id: int, userId: int, expiresAt: null|DateTime, lastUsedAt: null|DateTime}
     */
    public function findPersonalApiTokenData(string $tokenHash, bool $emailVerificationRequired = false) : ?array
    {
        $data = $this->dbConnection->fetchAssociative(
            'SELECT tokens.`id`, tokens.`user_id`, tokens.`expires_at`, tokens.`last_used_at` '
            . 'FROM `user_api_token` tokens '
            . 'JOIN `user` users ON users.`id` = tokens.`user_id` '
            . 'WHERE tokens.`token_hash` = ? AND users.`is_enabled` = 1'
            . ($emailVerificationRequired === true ? ' AND users.`email_verified_at` IS NOT NULL' : ''),
            [$tokenHash],
        );

        if ($data === false) {
            return null;
        }

        return [
            'id' => (int)$data['id'],
            'userId' => (int)$data['user_id'],
            'expiresAt' => $data['expires_at'] === null
                ? null
                : DateTime::createFromString((string)$data['expires_at']),
            'lastUsedAt' => $data['last_used_at'] === null
                ? null
                : DateTime::createFromString((string)$data['last_used_at']),
        ];
    }

    public function updatePersonalApiTokenLastUsedAt(
        int $tokenId,
        DateTime $lastUsedAt,
        DateTime $lastUsedUpdateThreshold,
    ) : void {
        $this->dbConnection->executeStatement(
            'UPDATE `user_api_token` SET `last_used_at` = ? '
            . 'WHERE `id` = ? AND (`last_used_at` IS NULL OR `last_used_at` < ?)',
            [(string)$lastUsedAt, $tokenId, (string)$lastUsedUpdateThreshold],
        );
    }

    public function findJellyfinAuthenticationData(int $userId) : ?array
    {
        $jellyfinAuthenticationData = $this->dbConnection->fetchAllAssociative(
            'SELECT `jellyfin_access_token`, `jellyfin_user_id`, `jellyfin_server_url` 
            FROM `user` WHERE `id` = ?',
            [$userId],
        );

        if (empty($jellyfinAuthenticationData[0]) === true) {
            return null;
        }

        return $jellyfinAuthenticationData[0];
    }

    public function findJellyfinServerUrl(int $userId) : ?string
    {
        $JellyfinServerUrl = $this->dbConnection->fetchOne('SELECT `jellyfin_server_url` FROM `user` WHERE `id` = ?', [$userId]);

        if ($JellyfinServerUrl === false) {
            return null;
        }

        return $JellyfinServerUrl;
    }

    public function findJellyfinUserId(int $userId) : ?string
    {
        $jellyfinUserId = $this->dbConnection->fetchOne('SELECT `jellyfin_user_id` FROM `user` WHERE `id` = ?', [$userId]);

        if ($jellyfinUserId === false) {
            return null;
        }

        return $jellyfinUserId;
    }

    public function findPlexAccessToken(int $userId) : ?string
    {
        $plexAccessToken = $this->dbConnection->fetchOne('SELECT `plex_access_token` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexAccessToken === false) {
            return null;
        }

        return $plexAccessToken;
    }

    public function findPlexClientId(int $userId) : ?string
    {
        $plexClientId = $this->dbConnection->fetchOne('SELECT `plex_client_id` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexClientId === false) {
            return null;
        }

        return $plexClientId;
    }

    public function findPlexServerUrl(int $userId) : ?string
    {
        $plexServerUrl = $this->dbConnection->fetchOne('SELECT `plex_server_url` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexServerUrl === false) {
            return null;
        }

        return $plexServerUrl;
    }

    public function findTOTPUri(int $userId) : ?string
    {
        $totpUri = $this->dbConnection->fetchOne('SELECT `totp_uri` FROM `user` WHERE `id` = ?', [$userId]);

        if ($totpUri === false) {
            return null;
        }

        return $totpUri;
    }

    public function findTemporaryPlexCode(int $userId) : ?string
    {
        $plexCode = $this->dbConnection->fetchOne('SELECT `plex_client_temporary_code` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexCode === false) {
            return null;
        }

        return $plexCode;
    }

    public function findTraktClientId(int $userId) : ?string
    {
        $plexWebhookId = $this->dbConnection->fetchOne('SELECT `trakt_client_id` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexWebhookId === false) {
            return null;
        }

        return $plexWebhookId;
    }

    public function findTraktUserName(int $userId) : ?string
    {
        $plexWebhookId = $this->dbConnection->fetchOne('SELECT `trakt_user_name` FROM `user` WHERE `id` = ?', [$userId]);

        if ($plexWebhookId === false) {
            return null;
        }

        return $plexWebhookId;
    }

    public function findUserByEmail(string $email) : ?UserEntity
    {
        $data = $this->dbConnection->fetchAssociative('SELECT * FROM `user` WHERE `email` = ?', [$email]);

        if (empty($data) === true) {
            return null;
        }

        return UserEntity::createFromArray($data);
    }

    public function findUserById(int $userId) : ?UserEntity
    {
        $data = $this->dbConnection->fetchAssociative('SELECT * FROM `user` WHERE `id` = ?', [$userId]);

        if (empty($data) === true) {
            return null;
        }

        return UserEntity::createFromArray($data);
    }

    public function findUserByName(string $name) : ?UserEntity
    {
        $data = $this->dbConnection->fetchAssociative('SELECT * FROM `user` WHERE `name` = ?', [$name]);

        if (empty($data) === true) {
            return null;
        }

        return UserEntity::createFromArray($data);
    }

    public function findUserByPendingEmail(string $email) : ?UserEntity
    {
        $data = $this->dbConnection->fetchAssociative('SELECT * FROM `user` WHERE `pending_email` = ?', [$email]);

        if (empty($data) === true) {
            return null;
        }

        return UserEntity::createFromArray($data);
    }

    public function findUserIdByAuthToken(string $token) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `user_id` FROM `user_auth_token` WHERE `token` = ?', [$token]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function findUserIdByEmbyWebhookId(string $webhookId) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `id` FROM `user` WHERE `emby_webhook_uuid` = ?', [$webhookId]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function findUserIdByJellyfinWebhookId(string $webhookId) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `id` FROM `user` WHERE `jellyfin_webhook_uuid` = ?', [$webhookId]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function findUserIdByKodiWebhookId(string $webhookId) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `id` FROM `user` WHERE `kodi_webhook_uuid` = ?', [$webhookId]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function findUserIdByPlexWebhookId(string $webhookId) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `id` FROM `user` WHERE `plex_webhook_uuid` = ?', [$webhookId]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function findUserIdByRadarrFeedId(string $feedId) : ?int
    {
        $id = $this->dbConnection->fetchOne('SELECT `id` FROM `user` WHERE `radarr_feed_uuid` = ?', [$feedId]);

        if ($id === false) {
            return null;
        }

        return (int)$id;
    }

    public function getCountOfUsers() : int
    {
        $count = $this->dbConnection->fetchOne('SELECT COUNT(*) FROM user');

        if ($count === false) {
            throw new RuntimeException('Could not fetch user count.');
        }

        return $count;
    }

    public function hasHiddenPerson(int $userId, int $personId) : bool
    {
        $userPersonSettings = $this->dbConnection->fetchAllAssociative(
            'SELECT * FROM user_person_settings WHERE user_id = ? AND person_id = ?',
            [$userId, $personId],
        );

        if (isset($userPersonSettings[0]['is_hidden_in_top_lists']) === false) {
            return false;
        }

        return (bool)$userPersonSettings[0]['is_hidden_in_top_lists'];
    }

    public function isLocationsEnabled(int $userId) : bool
    {
        $userPersonSettings = $this->dbConnection->fetchAllAssociative(
            'SELECT locations_enabled FROM user WHERE id = ?',
            [$userId],
        );

        return (bool)$userPersonSettings[0]['locations_enabled'];
    }

    public function setEmbyWebhookId(int $userId, ?string $embyWebhookId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'emby_webhook_uuid' => $embyWebhookId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function setJellyfinWebhookId(int $userId, ?string $jellyfinWebhookId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_webhook_uuid' => $jellyfinWebhookId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function setKodiWebhookId(int $userId, ?string $kodiWebhookId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'kodi_webhook_uuid' => $kodiWebhookId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function setPlexWebhookId(int $userId, ?string $plexWebhookId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_webhook_uuid' => $plexWebhookId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function setRadarrFeedId(int $userId, ?string $radarrFeedId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'radarr_feed_uuid' => $radarrFeedId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateCoreAccountChangesDisabled(int $userId, bool $coreAccountChangesDisabled) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'core_account_changes_disabled' => $coreAccountChangesDisabled === true ? 1 : 0,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateCountry(int $userId, ?string $country) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'country' => $country,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateDateFormatId(int $userId, int $dateFormat) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'date_format_id' => $dateFormat,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateDisplayCharacterNames(int $userId, bool $displayCharacterNames) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'display_character_names' => (int)$displayCharacterNames,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateDisplayImdbRating(int $userId, bool $displayImdbRating) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'display_imdb_rating' => (int)$displayImdbRating,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateDisplayTmdbRating(int $userId, bool $displayTmdbRating) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'display_tmdb_rating' => (int)$displayTmdbRating,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMovieTitleDisplay(int $userId, MovieTitleDisplay $movieTitleDisplay) : void
    {
        $this->dbConnection->update(
            'user',
            ['movie_title_display' => (string)$movieTitleDisplay],
            ['id' => $userId],
        );
    }

    public function updateEmail(int $userId, string $email) : void
    {
        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $email) : void {
                $currentEmail = $connection->fetchOne('SELECT `email` FROM `user` WHERE `id` = ?', [$userId]);
                if ($currentEmail === false || $currentEmail === $email) {
                    return;
                }

                $connection->update(
                    'user',
                    [
                        'email' => $email,
                        'pending_email' => null,
                        'email_verified_at' => null,
                    ],
                    [
                        'id' => $userId,
                    ],
                );
                $connection->delete('user_email_verification_token', ['user_id' => $userId]);
            },
        );
    }

    public function updatePendingEmail(int $userId, string $email) : void
    {
        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $email) : void {
                $connection->update('user', ['pending_email' => $email], ['id' => $userId]);
                $connection->delete('user_email_verification_token', ['user_id' => $userId]);
            },
        );
    }

    public function clearPendingEmail(int $userId) : void
    {
        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId) : void {
                $connection->update('user', ['pending_email' => null], ['id' => $userId]);
                $connection->delete('user_email_verification_token', ['user_id' => $userId]);
            },
        );
    }

    public function updateEmbyScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'emby_scrobble_views' => (int)$scrobbleWatches,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateExtendedDashboardRows(int $userId, ?string $extendedRows) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'dashboard_extended_rows' => $extendedRows,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateIsAdmin(int $userId, bool $isAdmin) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'is_admin' => (int)$isAdmin,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateIsEnabledAndRevokeAuthTokens(int $userId, bool $isEnabled) : void
    {
        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $isEnabled) : void {
                $connection->update(
                    'user',
                    ['is_enabled' => (int)$isEnabled],
                    ['id' => $userId],
                );

                if ($isEnabled === false) {
                    $connection->delete('user_auth_token', ['user_id' => $userId]);
                }
            },
        );
    }

    public function updateJellyfinAuthentication(int $userId, JellyfinAuthenticationData $jellyfinAuthenticationData) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_access_token' => (string)$jellyfinAuthenticationData->getAccessToken(),
                'jellyfin_user_id' => (string)$jellyfinAuthenticationData->getUserId(),
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateJellyfinScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_scrobble_views' => (int)$scrobbleWatches,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateJellyfinServerUrl(int $userId, ?Url $serverUrl) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_server_url' => (string)$serverUrl,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateJellyfinSyncEnabled(int $userId, bool $enabledSync) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'jellyfin_sync_enabled' => (int)$enabledSync,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateKodiScrobblerOptions(int $userId, bool $scrobbleWatches) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'kodi_scrobble_views' => (int)$scrobbleWatches,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateLocationsEnabled(int $userId, bool $locationsEnabled) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'locations_enabled' => (int)$locationsEnabled,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMastodonAccessToken(int $userId, ?string $mastodonAccessToken) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'mastodon_access_token' => $mastodonAccessToken,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMastodonPostAutomatic(int $userId, bool $mastodonPostAutomatic) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'mastodon_post_automatic' => (int)$mastodonPostAutomatic,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMastodonPostEnabled(int $userId, bool $mastodonPostEnabled) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'mastodon_enabled' => (int)$mastodonPostEnabled,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMastodonPostVisibility(int $userId, ?string $mastodonPostVisibility) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'mastodon_post_visibility' => $mastodonPostVisibility,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateMastodonUsername(int $userId, ?string $mastodonUsername) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'mastodon_username' => $mastodonUsername,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateName(int $userId, string $name) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'name' => $name,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateOrderDashboardRows(int $userId, ?string $orderRows) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'dashboard_order_rows' => $orderRows,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updatePasswordAndRevokeAuthTokens(int $userId, string $passwordHash) : void
    {
        $this->dbConnection->transactional(
            static function (Connection $connection) use ($userId, $passwordHash) : void {
                $connection->update(
                    'user',
                    [
                        'password' => $passwordHash,
                    ],
                    [
                        'id' => $userId,
                    ],
                );
                $connection->delete('user_auth_token', ['user_id' => $userId]);
            },
        );
    }

    public function updatePlexAccessToken(int $userId, ?string $accessToken) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_access_token' => $accessToken
            ],
            [
                'id' => $userId
            ],
        );
    }

    public function updatePlexAccountId(int $userId, ?string $accountId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_account_id' => $accountId
            ],
            [
                'id' => $userId
            ],
        );
    }

    public function updatePlexClientId(int $userId, ?int $plexClientId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_client_id' => $plexClientId
            ],
            [
                'id' => $userId
            ],
        );
    }

    public function updatePlexScrobblerOptions(int $userId, bool $scrobbleWatches, bool $scrobbleRatings) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_scrobble_views' => (int)$scrobbleWatches,
                'plex_scrobble_ratings' => (int)$scrobbleRatings,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updatePlexServerUrl(int $userId, ?Url $plexServerUrl) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_server_url' => (string)$plexServerUrl
            ],
            [
                'id' => $userId
            ],
        );
    }

    public function updatePrivacyLevel(int $userId, int $privacyLevel) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'privacy_level' => $privacyLevel,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    /** @param array<string, bool|int|string|null> $preferences */
    public function updatePreferences(int $userId, array $preferences) : void
    {
        $columns = [];
        foreach ($preferences as $field => $value) {
            $column = self::PREFERENCE_COLUMNS[$field] ?? throw new RuntimeException('Unsupported preference: ' . $field);

            $columns[$column] = is_bool($value) === true ? (int)$value : $value;
        }

        $this->dbConnection->update('user', $columns, ['id' => $userId]);
    }

    public function updateTemporaryPlexClientCode(int $userId, ?string $plexClientCode) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'plex_client_temporary_code' => $plexClientCode
            ],
            [
                'id' => $userId
            ],
        );
    }

    public function consumeTotpTimeStep(int $userId, string $totpUri, int $timeStep) : bool
    {
        // Compare the exact verified URI even if the database collation ignores case.
        return $this->dbConnection->executeStatement(
            'UPDATE `user` SET totp_last_used_step = ? WHERE id = ? AND HEX(totp_uri) = HEX(?) '
            . 'AND (totp_last_used_step IS NULL OR totp_last_used_step < ?)',
            [$timeStep, $userId, $totpUri, $timeStep],
        ) === 1;
    }

    public function updateTotpUri(int $userId, ?string $totpUri) : void
    {
        $this->dbConnection->executeStatement(
            'UPDATE `user` SET '
            . 'totp_last_used_step = CASE WHEN totp_uri IS NOT NULL AND HEX(totp_uri) = HEX(?) THEN totp_last_used_step ELSE NULL END, '
            . 'totp_uri = ? WHERE id = ?',
            [$totpUri, $totpUri, $userId],
        );
    }

    public function updateTraktClientId(int $userId, ?string $traktClientId) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'trakt_client_id' => $traktClientId,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateTraktUserName(int $userId, ?string $traktUserName) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'trakt_user_name' => $traktUserName,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateVisibleDashboardRows(int $userId, ?string $visibleRows) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'dashboard_visible_rows' => $visibleRows,
            ],
            [
                'id' => $userId,
            ],
        );
    }

    public function updateWatchlistAutomaticRemovalEnabled(int $userId, bool $watchlistAutomaticRemovalEnabled) : void
    {
        $this->dbConnection->update(
            'user',
            [
                'watchlist_automatic_removal_enabled' => (int)$watchlistAutomaticRemovalEnabled,
            ],
            [
                'id' => $userId,
            ],
        );
    }
}
