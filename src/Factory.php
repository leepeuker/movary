<?php declare(strict_types=1);

namespace Movary;

use Doctrine\DBAL;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Dotenv\Dotenv;
use GuzzleHttp;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Movary\Api\Imdb;
use Movary\Api\Tmdb;
use Movary\Api\Tmdb\TmdbUrlGenerator;
use Movary\Api\Trakt\Cache\User\Movie\Watched;
use Movary\Api\Trakt\TraktApi;
use Movary\Api\Trakt\TraktClient;
use Movary\Command\CreatePublicStorageLink;
use Movary\Domain\Movie\MovieApi;
use Movary\Domain\Movie\Review\MovieReviewApi;
use Movary\Domain\Movie\Watchlist\MovieWatchlistApi;
use Movary\Domain\User\Service\Authentication;
use Movary\Domain\User\Service\CurrentWebUser;
use Movary\Domain\User\Service\EmailVerificationPolicy;
use Movary\Domain\User\Service\EmailVerificationRequestService;
use Movary\Domain\User\Service\PasswordPolicy;
use Movary\Domain\User\UserApi;
use Movary\HttpController\Api\OpenApiController;
use Movary\HttpController\Web\AuthenticationController;
use Movary\HttpController\Web\CreateUserController;
use Movary\HttpController\Web\JobController;
use Movary\HttpController\Web\Mapper\JobScheduleRequestMapper;
use Movary\HttpController\Web\Mapper\TmdbImageCacheJobRequestMapper;
use Movary\HttpController\Web\Mapper\TmdbSyncJobRequestMapper;
use Movary\JobQueue\JobQueueApi;
use Movary\JobQueue\JobScheduleApi;
use Movary\JobQueue\JobScheduleProcessor;
use Movary\JobQueue\JobQueueScheduler;
use Movary\Service\ApplicationUrlService;
use Movary\Service\AssetUrlGenerator;
use Movary\Service\DatabaseMigration\MigrationCoordinator;
use Movary\Service\Email\EmailSupport;
use Movary\Service\Export\ExportService;
use Movary\Service\Export\ExportWriter;
use Movary\Service\FlashMessage\FlashMessageCookieCodec;
use Movary\Service\FlashMessage\FlashMessageService;
use Movary\Service\ImageCacheService;
use Movary\Service\ImageUrlService;
use Movary\Service\JobProcessor;
use Movary\Service\Letterboxd\Service\LetterboxdCsvValidator;
use Movary\Service\ServerSettings;
use Movary\Service\SlugifyService;
use Movary\Util\File;
use Movary\ValueObject\Config;
use Movary\ValueObject\DateFormat;
use Movary\ValueObject\DateTime;
use Movary\ValueObject\Http\Request;
use Movary\ValueObject\MovieTitleDisplay;
use Phinx\Console\PhinxApplication;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Twig;
use Twig\TwigFilter;
use Twig\TwigFunction;

class Factory
{
    private const string DEFAULT_DATABASE_SQLITE = 'storage/movary.sqlite';

    private const string DEFAULT_DATABASE_MODE = 'sqlite';

    private const string SRC_DIRECTORY_NAME = 'src';

    private const int DEFAULT_MIN_RUNTIME_IN_SECONDS_FOR_JOB_PROCESSING = 15;

    private const string DEFAULT_DATABASE_MYSQL_CHARSET = 'utf8mb4';

    private const string DEFAULT_DATABASE_MYSQL_COLLATION = 'utf8mb4_unicode_ci';

    private const int DEFAULT_DATABASE_MYSQL_PORT = 3306;

    private const string DEFAULT_LOG_LEVEL = LogLevel::WARNING;

    private const bool DEFAULT_TMDB_IMAGE_CACHING = false;

    private const bool DEFAULT_LOG_ENABLE_STACKTRACE = false;

    private const bool DEFAULT_ENABLE_FILE_LOGGING = true;

    public static function createConfig(ContainerInterface $container) : Config
    {
        $dotenv = Dotenv::createMutable(self::createDirectoryAppRoot());
        $dotenv->safeLoad();

        $fpmEnvironment = $_ENV;
        $systemEnvironment = getenv();

        return new Config(
            $container->get(File::class),
            array_merge($fpmEnvironment, $systemEnvironment),
        );
    }

    public static function createApplicationSecret(Config $config) : Service\ApplicationSecret
    {
        return new Service\ApplicationSecret($config->getAsString('APPLICATION_SECRET'));
    }

    public static function createCreatePublicStorageLink(ContainerInterface $container) : CreatePublicStorageLink
    {
        return new CreatePublicStorageLink(
            $container->get(File::class),
            self::createDirectoryStorageApp(),
            self::createDirectoryAppRoot(),
        );
    }

    public static function createCurrentHttpRequest() : Request
    {
        return Request::createFromGlobals();
    }

    public static function createDatabaseMigrationMigrateCommand(ContainerInterface $container) : Command\DatabaseMigrationMigrate
    {
        return new Command\DatabaseMigrationMigrate(
            $container->get(PhinxApplication::class),
            self::createDirectoryAppRoot() . 'settings/phinx.php',
            $container->get(MigrationCoordinator::class),
        );
    }

    public static function createDatabaseMigrationGenerateCommand(
        ContainerInterface $container,
    ) : Command\DatabaseMigrationGenerate {
        return new Command\DatabaseMigrationGenerate(
            $container->get(DependencyFactory::class),
        );
    }

    public static function createDatabaseMigrationRollbackCommand(ContainerInterface $container) : Command\DatabaseMigrationRollback
    {
        return new Command\DatabaseMigrationRollback(
            $container->get(PhinxApplication::class),
            self::createDirectoryAppRoot() . 'settings/phinx.php',
            $container->get(Service\DatabaseMigration\MigrationStateDetector::class),
            $container->get(DependencyFactory::class),
        );
    }

    public static function createDatabaseMigrationStatusCommand(ContainerInterface $container) : Command\DatabaseMigrationStatus
    {
        return new Command\DatabaseMigrationStatus(
            $container->get(PhinxApplication::class),
            self::createDirectoryAppRoot() . 'settings/phinx.php',
            $container->get(Service\DatabaseMigration\MigrationStateDetector::class),
            $container->get(DependencyFactory::class),
        );
    }

    public static function createDbConnection(Config $config) : DBAL\Connection
    {
        $databaseMode = self::getDatabaseMode($config);
        $databaseMysqlSocket = self::getDatabaseMysqlSocket($config);

        $connectionConfig = match ($databaseMode) {
            'sqlite' => [
                'driver' => 'sqlite3',
                'path' => self::createDirectoryAppRoot() . $config->getAsString('DATABASE_SQLITE', self::DEFAULT_DATABASE_SQLITE),
            ],
            'mysql' => [
                'driver' => 'pdo_mysql',
                'dbname' => $config->getAsString('DATABASE_MYSQL_NAME'),
                'user' => $config->getAsString('DATABASE_MYSQL_USER'),
                'password' => $config->getAsString('DATABASE_MYSQL_PASSWORD'),
                'charset' => self::getDatabaseMysqlCharset($config),
                'defaultTableOptions' => [
                    'charset' => self::getDatabaseMysqlCharset($config),
                    'collation' => self::getDatabaseMysqlCollation($config),
                    'engine' => 'InnoDB',
                ],
            ],
            default => throw new RuntimeException('Not supported database mode: ' . $databaseMode)
        };

        if ($databaseMode === 'mysql') {
            if ($databaseMysqlSocket === null) {
                $connectionConfig['host'] = $config->getAsString('DATABASE_MYSQL_HOST');
                $connectionConfig['port'] = self::getDatabaseMysqlPort($config);
            } else {
                $connectionConfig['unix_socket'] = $databaseMysqlSocket;
            }
        }

        $connection = DBAL\DriverManager::getConnection($connectionConfig);

        if ($databaseMode === 'sqlite') {
            $connection->executeQuery('PRAGMA busy_timeout = 3000');
            $connection->executeQuery('PRAGMA foreign_keys = ON');
        }

        return $connection;
    }

    public static function createDoctrineMigrationDependencyFactory(
        ContainerInterface $container,
    ) : DependencyFactory {
        $dependencyFactory = DependencyFactory::fromConnection(
            new ConfigurationArray([
                'migrations_paths' => [
                    'Movary\\DatabaseMigration' => self::createDirectoryAppRoot() . 'db/migrations/doctrine',
                ],
                'table_storage' => [
                    'table_name' => 'doctrine_migration_versions',
                ],
                'all_or_nothing' => false,
                'transactional' => false,
                'check_database_platform' => true,
            ]),
            new ExistingConnection($container->get(DBAL\Connection::class)),
            $container->get(LoggerInterface::class),
        );
        return $dependencyFactory;
    }

    public static function createMigrationStateDetector(
        ContainerInterface $container,
        Config $config,
    ) : Service\DatabaseMigration\MigrationStateDetector {
        $migrationFiles = glob(
            self::createDirectoryAppRoot() . 'db/migrations/' . self::getDatabaseMode($config) . '/*.php',
        );
        if ($migrationFiles === false || $migrationFiles === []) {
            throw new RuntimeException('Could not find the legacy database migration history.');
        }

        $versions = [];
        foreach ($migrationFiles as $migrationFile) {
            if (preg_match('/^(\d{14})_/', basename($migrationFile), $matches) !== 1) {
                throw new RuntimeException('Invalid legacy database migration filename: ' . $migrationFile);
            }
            $versions[] = (int)$matches[1];
        }
        sort($versions);

        return new Service\DatabaseMigration\MigrationStateDetector(
            $container->get(DBAL\Connection::class),
            $versions,
        );
    }

    public static function createExportService(ContainerInterface $container) : ExportService
    {
        return new ExportService(
            $container->get(MovieApi::class),
            $container->get(MovieWatchlistApi::class),
            $container->get(MovieReviewApi::class),
            $container->get(ExportWriter::class),
            self::createDirectoryStorage(),
        );
    }

    public static function createFlashMessageService(
        ContainerInterface $container,
        Service\ApplicationSecret $applicationSecret,
    ) : FlashMessageService {
        return new FlashMessageService(
            new FlashMessageCookieCodec($applicationSecret),
            $container->get(Util\Cookie::class),
            static fn() : int => time(),
        );
    }

    public static function createHttpClient() : ClientInterface
    {
        return new GuzzleHttp\Client(['timeout' => 4]);
    }

    public static function createSafeHttpClient(ContainerInterface $container) : Util\SafeHttpClient
    {
        return new Util\SafeHttpClient($container->get(Util\UrlValidator::class), []);
    }

    public static function createImageCacheService(ContainerInterface $container) : ImageCacheService
    {
        return new ImageCacheService(
            $container->get(File::class),
            $container->get(LoggerInterface::class),
            $container->get(ClientInterface::class),
            $container->get(DBAL\Connection::class),
            self::createDirectoryAppRoot() . 'public/',
            '/storage/images/',
        );
    }

    public static function createImdbApi(ContainerInterface $container) : Imdb\ImdbApi
    {
        return new Imdb\ImdbApi(
            $container->get(Imdb\ImdbClient::class),
            $container->get(Imdb\ImdbDatasetService::class),
            $container->get(Imdb\ImdbUrlGenerator::class),
            $container->get(LoggerInterface::class),
            $container->get(File::class),
            self::createDirectoryStorageApp(),
        );
    }

    public static function createJellyfinController(ContainerInterface $container, Config $config) : HttpController\Web\JellyfinController
    {
        return new HttpController\Web\JellyfinController(
            $container->get(Authentication::class),
            $container->get(UserApi::class),
            $container->get(Service\Jellyfin\JellyfinScrobbler::class),
            $container->get(Service\WebhookUrlBuilder::class),
            $container->get(LoggerInterface::class),
            $container->get(Api\Jellyfin\JellyfinApi::class),
            $container->get(Util\UrlValidator::class),
            self::parseServerUrlAllowlist($config->getAsString('JELLYFIN_URL_ALLOWLIST', '')),
        );
    }

    public static function createJellyfinClient(ContainerInterface $container, Config $config) : Api\Jellyfin\JellyfinClient
    {
        $allowlist = self::parseServerUrlAllowlist($config->getAsString('JELLYFIN_URL_ALLOWLIST', ''));

        return new Api\Jellyfin\JellyfinClient(
            new Util\SafeHttpClient($container->get(Util\UrlValidator::class), $allowlist),
            $container->get(Service\ServerSettings::class),
        );
    }

    public static function createJobController(ContainerInterface $container) : JobController
    {
        return new JobController(
            $container->get(Authentication::class),
            $container->get(JobQueueApi::class),
            $container->get(LetterboxdCsvValidator::class),
            $container->get(FlashMessageService::class),
            $container->get(ApplicationUrlService::class),
            $container->get(TmdbSyncJobRequestMapper::class),
            $container->get(TmdbImageCacheJobRequestMapper::class),
            $container->get(JobScheduleRequestMapper::class),
            $container->get(JobScheduleApi::class),
            self::createDirectoryStorageApp(),
        );
    }

    public static function createJobQueueScheduler(ContainerInterface $container, Config $config) : JobQueueScheduler
    {
        return new JobQueueScheduler(
            $container->get(JobQueueApi::class),
            self::getTmdbEnabledImageCaching($config),
        );
    }

    public static function createAuthenticationController(ContainerInterface $container, Config $config) : AuthenticationController
    {
        return new AuthenticationController(
            $container->get(Twig\Environment::class),
            $container->get(Service\Email\EmailSupport::class),
            $config->getAsBool('ENABLE_REGISTRATION', false),
            $config->getAsStringNullable('DEFAULT_LOGIN_EMAIL'),
            $config->getAsStringNullable('DEFAULT_LOGIN_PASSWORD'),
            $container->get(Authentication::class),
        );
    }

    public static function createCreateUserController(ContainerInterface $container, Config $config) : CreateUserController
    {
        return new CreateUserController(
            $container->get(Twig\Environment::class),
            $container->get(Authentication::class),
            $container->get(UserApi::class),
            $container->get(FlashMessageService::class),
            $container->get(ApplicationUrlService::class),
            $container->get(EmailVerificationPolicy::class),
            $container->get(EmailVerificationRequestService::class),
            $config->getAsBool('REGISTRATION_DEFAULT_USER_ENABLED', false),
        );
    }

    public static function createLineFormatter(Config $config) : LineFormatter
    {
        $formatter = new LineFormatter(LineFormatter::SIMPLE_FORMAT, LineFormatter::SIMPLE_DATE);

        $enableStackTrace = $config->getAsBool('LOG_ENABLE_STACKTRACE', self::DEFAULT_LOG_ENABLE_STACKTRACE);

        $formatter->includeStacktraces($enableStackTrace);

        return $formatter;
    }

    public static function createLogger(ContainerInterface $container, Config $config) : LoggerInterface
    {
        $logger = new Logger('movary');

        $logger->pushHandler(self::createLoggerStreamHandlerStdout($container, $config));

        $enableFileLogging = $config->getAsBool('LOG_ENABLE_FILE_LOGGING', self::DEFAULT_ENABLE_FILE_LOGGING);

        if ($enableFileLogging === true) {
            $logger->pushHandler(self::createLoggerStreamHandlerFile($container, $config));
        }

        return $logger;
    }

    public static function createMiddlewareServerHasRegistrationEnabled(
        ContainerInterface $container,
        Config $config,
    ) : HttpController\Web\Middleware\ServerHasRegistrationEnabled {
        return new HttpController\Web\Middleware\ServerHasRegistrationEnabled(
            $container->get(UserApi::class),
            $container->get(ApplicationUrlService::class),
            $config->getAsBool('ENABLE_REGISTRATION', false),
        );
    }

    public static function createOpenApiController(ContainerInterface $container) : OpenApiController
    {
        return new OpenApiController(
            $container->get(File::class),
            $container->get(ServerSettings::class),
            $container->get(ApplicationUrlService::class),
            self::createDirectoryDocs(),
        );
    }

    public static function createPlexController(ContainerInterface $container, Config $config) : HttpController\Web\PlexController
    {
        return new HttpController\Web\PlexController(
            $container->get(Authentication::class),
            $container->get(UserApi::class),
            $container->get(Service\Plex\PlexScrobbler::class),
            $container->get(Api\Plex\PlexApi::class),
            $container->get(Service\WebhookUrlBuilder::class),
            $container->get(LoggerInterface::class),
            $container->get(Service\ApplicationUrlService::class),
            $container->get(Util\UrlValidator::class),
            $container->get(Service\PlexCallbackStateService::class),
            $container->get(CurrentWebUser::class),
            self::parseServerUrlAllowlist($config->getAsString('PLEX_URL_ALLOWLIST', '')),
        );
    }

    public static function createPlexUserClient(ContainerInterface $container, Config $config) : Api\Plex\PlexUserClient
    {
        $allowlist = self::parseServerUrlAllowlist($config->getAsString('PLEX_URL_ALLOWLIST', ''));

        return new Api\Plex\PlexUserClient(
            new Util\SafeHttpClient($container->get(Util\UrlValidator::class), $allowlist),
            $container->get(Service\ServerSettings::class),
        );
    }

    public static function createPlexTvClient(ContainerInterface $container, Config $config) : Api\Plex\PlexTvClient
    {
        $allowlist = self::parseServerUrlAllowlist($config->getAsString('PLEX_URL_ALLOWLIST', ''));

        return new Api\Plex\PlexTvClient(
            new Util\SafeHttpClient($container->get(Util\UrlValidator::class), $allowlist),
            $container->get(Service\ServerSettings::class),
        );
    }

    public static function createTmdbApiClient(ContainerInterface $container) : Tmdb\TmdbClient
    {
        return new Tmdb\TmdbClient(
            $container->get(ClientInterface::class),
            $container->get(ServerSettings::class),
        );
    }

    public static function createTraktApi(ContainerInterface $container) : TraktApi
    {
        return new TraktApi(
            $container->get(TraktClient::class),
            $container->get(Watched\Service::class),
        );
    }

    // phpcs:ignore Generic.Metrics.CyclomaticComplexity
    public static function createTwigEnvironment(ContainerInterface $container) : Twig\Environment
    {
        $twig = new Twig\Environment($container->get(Twig\Loader\LoaderInterface::class));

        $currentRequest = $container->get(Request::class);
        $routeUsername = $currentRequest->getRouteParameters()['username'] ?? null;
        $routenameSlugSuffix = $currentRequest->getRouteParameters()['nameSlugSuffix'] ?? null;

        $user = $container->get(CurrentWebUser::class)->findUser();

        $twig->addGlobal('loggedIn', $user !== null);

        $dateFormatPhp = DateFormat::getPhpDefault();
        $dataFormatJavascript = DateFormat::getJavascriptDefault();
        if ($user !== null) {
            $dateFormatPhp = DateFormat::getPhpById($user->getDateFormatId());
            $dataFormatJavascript = DateFormat::getJavascriptById($user->getDateFormatId());
        }

        $applicationUrl = $container->get(ApplicationUrlService::class)->createApplicationUrl();
        if ($applicationUrl === '/') {
            $applicationUrl = '';
        }

        $twig->addGlobal('applicationUrl', $applicationUrl);
        $twig->addGlobal('applicationName', $container->get(ServerSettings::class)->getApplicationName() ?? 'Movary');
        $twig->addGlobal('applicationTimezone', $container->get(ServerSettings::class)->getApplicationTimezone() ?? DateTime::DEFAULT_TIME_ZONE);
        $twig->addGlobal('currentUserName', $user?->getName());
        $twig->addGlobal('currentUserIsAdmin', $user?->isAdmin());
        $twig->addGlobal('currentUserCountry', $user?->getCountry());
        $twig->addGlobal('currentUserLocationsEnabled', $user?->hasLocationsEnabled());
        $twig->addGlobal('currentUserMastodonEnabled', $user?->isMastodonEnabled());
        $twig->addGlobal('currentUserMastodonPostAutomatic', $user?->isMastodonPostAutomatic());
        $twig->addGlobal(
            'passwordResetAvailable',
            $user?->isAdmin() === true && $container->get(EmailSupport::class)->isPasswordResetAvailable(),
        );
        $twig->addGlobal('routeUsername', $routeUsername ?? null);
        $twig->addGlobal('dateFormatPhp', $dateFormatPhp);
        $twig->addGlobal('dateFormatJavascript', $dataFormatJavascript);
        $twig->addGlobal('requestUrlPath', $currentRequest->getPath());
        $twig->addGlobal('canonicalPath', preg_replace('/-?' . $routenameSlugSuffix . '$/', '', $currentRequest->getPath()));
        $twig->addGlobal('theme', $_COOKIE['theme'] ?? 'light');
        $twig->addGlobal('csrfToken', $container->get(Service\CsrfTokenProvider::class)->getToken());
        $twig->addGlobal('passwordMinimumLength', PasswordPolicy::MINIMUM_LENGTH);

        $assetUrlGenerator = new AssetUrlGenerator(
            $container->get(File::class),
            self::createDirectoryAppRoot() . 'public',
            $applicationUrl,
        );
        $twig->addFunction(new TwigFunction('js_url', [$assetUrlGenerator, 'generateJavascript']));
        $twig->addFunction(new TwigFunction('css_url', [$assetUrlGenerator, 'generateStylesheet']));
        $twig->addFunction(new TwigFunction('vendor_url', [$assetUrlGenerator, 'generateVendor']));

        // slugify filter for "nice looking" URLs
        //  turns names/movie titles into slugs for use in, e.g., "/…/14-freakier-friday/"
        $twig->addFilter(new TwigFilter('slugify', [$container->get(SlugifyService::class), 'slugify']));
        $movieTitleDisplay = $user?->getMovieTitleDisplay() ?? MovieTitleDisplay::createLocalized();
        $twig->addGlobal('movieTitleDisplay', (string)$movieTitleDisplay);
        $movieTitleFormatter = $container->get(Service\MovieTitleFormatter::class);
        $twig->addFilter(new TwigFilter(
            'movie_title',
            static fn(string $localizedTitle, ?string $originalTitle) : string => $movieTitleFormatter->format(
                $localizedTitle,
                $originalTitle,
                $movieTitleDisplay,
            ),
        ));

        return $twig;
    }

    public static function createTwigFilesystemLoader() : Twig\Loader\FilesystemLoader
    {
        return new Twig\Loader\FilesystemLoader(self::createDirectoryAppRoot() . 'templates');
    }

    public static function createUrlGenerator(ContainerInterface $container, Config $config) : ImageUrlService
    {
        return new ImageUrlService(
            $container->get(TmdbUrlGenerator::class),
            $container->get(ImageCacheService::class),
            $container->get(ApplicationUrlService::class),
            self::getTmdbEnabledImageCaching($config),
        );
    }

    public static function getDatabaseMode(Config $config) : string
    {
        return $config->getAsString('DATABASE_MODE', self::DEFAULT_DATABASE_MODE);
    }

    public static function getDatabaseMysqlCharset(mixed $config) : string
    {
        return $config->getAsString('DATABASE_MYSQL_CHARSET', self::DEFAULT_DATABASE_MYSQL_CHARSET);
    }

    public static function getDatabaseMysqlPort(Config $config) : int
    {
        return $config->getAsInt('DATABASE_MYSQL_PORT', self::DEFAULT_DATABASE_MYSQL_PORT);
    }

    public static function getDatabaseMysqlSocket(Config $config) : ?string
    {
        $socket = $config->getAsStringNullable('DATABASE_MYSQL_SOCKET');

        return $socket === '' ? null : $socket;
    }

    public static function getDatabaseSqlite(Config $config) : string
    {
        return $config->getAsString('DATABASE_SQLITE', self::DEFAULT_DATABASE_SQLITE);
    }

    private static function createDirectoryAppRoot() : string
    {
        return substr(__DIR__, 0, -strlen(self::SRC_DIRECTORY_NAME));
    }

    private static function createDirectoryDocs() : string
    {
        return self::createDirectoryAppRoot() . 'docs/';
    }

    private static function createDirectoryStorage() : string
    {
        return self::createDirectoryAppRoot() . 'storage/';
    }

    private static function createDirectoryStorageApp() : string
    {
        return self::createDirectoryStorage() . 'app/';
    }

    private static function createDirectoryStorageLogs() : string
    {
        return self::createDirectoryStorage() . 'logs/';
    }

    private static function createLoggerStreamHandlerFile(ContainerInterface $container, Config $config) : StreamHandler
    {
        $streamHandler = new StreamHandler(
            self::createDirectoryStorageLogs() . 'app.log',
            self::getLogLevel($config),
        );
        $streamHandler->setFormatter($container->get(LineFormatter::class));

        return $streamHandler;
    }

    private static function createLoggerStreamHandlerStdout(ContainerInterface $container, Config $config) : StreamHandler
    {
        $streamHandler = new StreamHandler('php://stdout', self::getLogLevel($config));
        $streamHandler->setFormatter($container->get(LineFormatter::class));

        return $streamHandler;
    }

    private static function getDatabaseMysqlCollation(Config $config) : string
    {
        return $config->getAsString('DATABASE_MYSQL_COLLATION', self::DEFAULT_DATABASE_MYSQL_COLLATION);
    }

    private static function getLogLevel(Config $config) : string
    {
        return $config->getAsString('LOG_LEVEL', self::DEFAULT_LOG_LEVEL);
    }

    private static function getTmdbEnabledImageCaching(Config $config) : bool
    {
        return $config->getAsBool('TMDB_ENABLE_IMAGE_CACHING', self::DEFAULT_TMDB_IMAGE_CACHING);
    }

    /** @return array<int, string> */
    private static function parseServerUrlAllowlist(string $allowlist) : array
    {
        return array_values(array_filter(array_map('trim', explode(',', $allowlist))));
    }

    public function createProcessJobCommand(ContainerInterface $container, Config $config) : Command\ProcessJobs
    {
        $minRuntimeInSeconds = $config->getAsInt('MIN_RUNTIME_IN_SECONDS_FOR_JOB_PROCESSING', self::DEFAULT_MIN_RUNTIME_IN_SECONDS_FOR_JOB_PROCESSING);

        return new Command\ProcessJobs(
            $container->get(JobQueueApi::class),
            $container->get(JobScheduleProcessor::class),
            $container->get(JobProcessor::class),
            $container->get(LoggerInterface::class),
            $minRuntimeInSeconds,
        );
    }
}
