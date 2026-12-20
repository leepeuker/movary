<?php declare(strict_types=1);

use Movary\Factory;

require_once(__DIR__ . '/vendor/autoload.php');

$builder = new DI\ContainerBuilder();
$builder->addDefinitions(
    [
        \Movary\ValueObject\Config::class => DI\factory([Factory::class, 'createConfig']),
        \Movary\Service\ApplicationSecret::class => DI\factory([Factory::class, 'createApplicationSecret']),
        \Movary\Api\Trakt\TraktApi::class => DI\factory([Factory::class, 'createTraktApi']),
        \Movary\Service\ImageCacheService::class => DI\factory([Factory::class, 'createImageCacheService']),
        \Movary\JobQueue\JobQueueScheduler::class => DI\factory([Factory::class, 'createJobQueueScheduler']),
        \Movary\Api\Imdb\ImdbApi::class => DI\factory([Factory::class, 'createImdbApi']),
        \Movary\Api\Jellyfin\JellyfinClient::class => DI\factory([Factory::class, 'createJellyfinClient']),
        \Movary\Api\Plex\PlexTvClient::class => DI\factory([Factory::class, 'createPlexTvClient']),
        \Movary\Api\Plex\PlexUserClient::class => DI\factory([Factory::class, 'createPlexUserClient']),
        \Movary\Api\Tmdb\TmdbClient::class => DI\factory([Factory::class, 'createTmdbApiClient']),
        \Movary\Service\ImageUrlService::class => DI\factory([Factory::class, 'createUrlGenerator']),
        \Movary\Service\FlashMessage\FlashMessageService::class => DI\factory(
            [Factory::class, 'createFlashMessageService'],
        ),
        \Movary\Service\Export\ExportService::class => DI\factory([Factory::class, 'createExportService']),
        \Movary\HttpController\Api\OpenApiController::class => DI\factory([Factory::class, 'createOpenApiController']),
        \Movary\HttpController\Web\AuthenticationController::class => DI\factory([Factory::class, 'createAuthenticationController']),
        \Movary\HttpController\Web\CreateUserController::class => DI\factory([Factory::class, 'createCreateUserController']),
        \Movary\HttpController\Web\JobController::class => DI\factory([Factory::class, 'createJobController']),
        \Movary\HttpController\Web\JellyfinController::class => DI\factory([Factory::class, 'createJellyfinController']),
        \Movary\HttpController\Web\PlexController::class => DI\factory([Factory::class, 'createPlexController']),
        \Movary\HttpController\Web\Middleware\ServerHasRegistrationEnabled::class => DI\factory([Factory::class, 'createMiddlewareServerHasRegistrationEnabled']),
        \Movary\ValueObject\Http\Request::class => DI\factory([Factory::class, 'createCurrentHttpRequest']),
        \Movary\Command\CreatePublicStorageLink::class => DI\factory([Factory::class, 'createCreatePublicStorageLink']),
        \Movary\Command\DatabaseMigrationStatus::class => DI\factory([Factory::class, 'createDatabaseMigrationStatusCommand']),
        \Movary\Command\DatabaseMigrationGenerate::class => DI\factory(
            [Factory::class, 'createDatabaseMigrationGenerateCommand'],
        ),
        \Movary\Command\DatabaseMigrationMigrate::class => DI\factory([Factory::class, 'createDatabaseMigrationMigrateCommand']),
        \Movary\Command\DatabaseMigrationRollback::class => DI\factory([Factory::class, 'createDatabaseMigrationRollbackCommand']),
        \Movary\Service\DatabaseMigration\MigrationStateDetector::class => DI\factory(
            [Factory::class, 'createMigrationStateDetector'],
        ),
        \Movary\Command\ProcessJobs::class => DI\factory([Factory::class, 'createProcessJobCommand']),
        \Psr\Http\Client\ClientInterface::class => DI\factory([Factory::class, 'createHttpClient']),
        \Movary\Util\SafeHttpClient::class => DI\factory([Factory::class, 'createSafeHttpClient']),
        \Psr\Log\LoggerInterface::class => DI\factory([Factory::class, 'createLogger']),
        \Doctrine\DBAL\Connection::class => DI\factory([Factory::class, 'createDbConnection']),
        \Doctrine\Migrations\DependencyFactory::class => DI\factory(
            [Factory::class, 'createDoctrineMigrationDependencyFactory'],
        ),
        \Twig\Loader\LoaderInterface::class => DI\factory([Factory::class, 'createTwigFilesystemLoader']),
        \Twig\Environment::class => DI\factory([Factory::class, 'createTwigEnvironment']),
        \Monolog\Formatter\LineFormatter::class => DI\factory([Factory::class, 'createLineFormatter']),
    ],
);

$container = $builder->build();

$timezone = $container->get(\Movary\ValueObject\Config::class)->getAsString('TIMEZONE', \Movary\ValueObject\DateTime::DEFAULT_TIME_ZONE);
/** @psalm-suppress ArgumentTypeCoercion */
date_default_timezone_set($timezone);

return $container;
