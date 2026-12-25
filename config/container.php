<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use PlayLater\Console\CachePruneCommand;
use PlayLater\Console\EnrichAlbumsCommand;
use PlayLater\Console\IngestSpotifyTagNewCommand;
use PlayLater\Console\MigrateLegacyCommand;
use PlayLater\Console\RefreshPopularityCommand;
use PlayLater\Domain\AlbumRepository;
use PlayLater\Ingest\ReleaseIngestor;
use PlayLater\Ingest\SpotifyTagNewProvider;
use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\ClientFactory;
use PlayLater\Spotify\ClientSecret;
use PlayLater\Spotify\PlaylistService;
use PlayLater\Spotify\SpotifyClient;
use PlayLater\Support\Healthchecks;
use PlayLater\Support\ProtectedSecret;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

return static function (array $settings): ContainerInterface {
    $builder = new ContainerBuilder();
    $builder->useAutowiring(true);

    $assetVersion = static function () use ($settings): string {
        $paths = [
            $settings['root'] . '/public/assets/css/site.css',
            $settings['root'] . '/public/assets/js/site.js',
            $settings['root'] . '/public/assets/js/analytics.js',
        ];

        $version = 0;

        foreach ($paths as $path) {
            $mtime = is_file($path) ? filemtime($path) : false;
            if ($mtime !== false) {
                $version = max($version, $mtime);
            }
        }

        return $version > 0 ? (string) $version : '1';
    };

    $builder->addDefinitions([
        'settings' => $settings,

        PDO::class => static function () use ($settings): PDO {
            $db = $settings['db'];
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']);

            return new PDO($dsn, $db['user'], ProtectedSecret::read('DB_PASS'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        },

        LoggerInterface::class => static function () use ($settings): LoggerInterface {
            $logger = new Logger('play-later');
            $level = $settings['debug'] ? Level::Debug : Level::Info;
            $logger->pushHandler(new StreamHandler('php://stderr', $level));
            $logger->pushHandler(new RotatingFileHandler($settings['var_dir'] . '/log/app.log', 14, $level));

            return $logger;
        },

        // PSR-16 cache pools: pages + spotify share one filesystem store, namespaced.
        'cache.spotify' => static fn(): Psr16Cache => new Psr16Cache(
            new FilesystemAdapter('spotify', 0, $settings['var_dir'] . '/cache'),
        ),
        'cache.app' => static fn(): Psr16Cache => new Psr16Cache(
            new FilesystemAdapter('app', 0, $settings['var_dir'] . '/cache'),
        ),

        LockFactory::class => static fn(): LockFactory => new LockFactory(
            new FlockStore($settings['var_dir'] . '/lock'),
        ),

        Twig::class => static function (ContainerInterface $c) use ($settings, $assetVersion): Twig {
            $twig = Twig::create($settings['root'] . '/templates', [
                'cache' => $settings['debug'] ? false : $settings['var_dir'] . '/cache/twig/' . basename($settings['root']),
                'strict_variables' => $settings['debug'],
            ]);
            $twig->getEnvironment()->addGlobal('ga_measurement_id', $settings['ga_measurement_id']);
            $twig->getEnvironment()->addGlobal('app_url', $settings['url']);
            $twig->getEnvironment()->addGlobal('asset_version', $assetVersion());

            return $twig;
        },

        Guard::class => static function (ContainerInterface $c): Guard {
            $guard = new Guard(new ResponseFactory());
            $guard->setPersistentTokenMode(true);

            return $guard;
        },

        ClientFactory::class => static fn(ContainerInterface $c): ClientFactory => new ClientFactory(
            $settings['spotify']['client_id'],
            ClientSecret::read(...),
            $settings['spotify']['redirect_uri'],
            $c->get('cache.spotify'),
            $c->get(LockFactory::class),
        ),

        SpotifyClient::class => static fn(ContainerInterface $c): SpotifyClient => new SpotifyClient(
            $c->get(ClientFactory::class),
            $c->get('cache.spotify'),
            $c->get(LoggerInterface::class),
        ),

        AuthService::class => static fn(ContainerInterface $c): AuthService => new AuthService(
            $c->get(ClientFactory::class),
            $settings['spotify']['scopes'],
            $c->get(LoggerInterface::class),
        ),

        PlaylistService::class => static fn(ContainerInterface $c): PlaylistService => new PlaylistService(
            $c->get(AuthService::class),
            $c->get('cache.spotify'),
            $c->get(LoggerInterface::class),
            $settings['spotify']['playlist_name'],
        ),

        AlbumRepository::class => static fn(ContainerInterface $c): AlbumRepository => new AlbumRepository(
            $c->get(PDO::class),
        ),

        // --- Console / ingestion module ---

        Healthchecks::class => static fn(): Healthchecks => new Healthchecks(),

        SpotifyTagNewProvider::class => static fn(ContainerInterface $c): SpotifyTagNewProvider => new SpotifyTagNewProvider(
            $c->get(SpotifyClient::class),
            $c->get(LoggerInterface::class),
        ),

        ReleaseIngestor::class => static fn(ContainerInterface $c): ReleaseIngestor => new ReleaseIngestor(
            $c->get(PDO::class),
            $c->get(LoggerInterface::class),
        ),

        IngestSpotifyTagNewCommand::class => static fn(ContainerInterface $c): IngestSpotifyTagNewCommand => new IngestSpotifyTagNewCommand(
            $c->get(SpotifyTagNewProvider::class),
            $c->get(ReleaseIngestor::class),
            $c->get(LockFactory::class),
            $c->get(Healthchecks::class),
            $c->get(LoggerInterface::class),
            $c->get('settings'),
        ),

        EnrichAlbumsCommand::class => static fn(ContainerInterface $c): EnrichAlbumsCommand => new EnrichAlbumsCommand(
            $c->get(PDO::class),
            $c->get(SpotifyClient::class),
            $c->get(LockFactory::class),
            $c->get(Healthchecks::class),
            $c->get(LoggerInterface::class),
            $c->get('settings'),
        ),

        RefreshPopularityCommand::class => static fn(ContainerInterface $c): RefreshPopularityCommand => new RefreshPopularityCommand(
            $c->get(PDO::class),
            $c->get(SpotifyClient::class),
            $c->get(LockFactory::class),
            $c->get(Healthchecks::class),
            $c->get(LoggerInterface::class),
            $c->get('settings'),
        ),

        MigrateLegacyCommand::class => static fn(ContainerInterface $c): MigrateLegacyCommand => new MigrateLegacyCommand(
            $c->get(PDO::class),
            $c->get(LockFactory::class),
            $c->get(Healthchecks::class),
            $c->get(LoggerInterface::class),
            $c->get('settings'),
        ),

        CachePruneCommand::class => static fn(ContainerInterface $c): CachePruneCommand => new CachePruneCommand(
            $c->get(LockFactory::class),
            $c->get(Healthchecks::class),
            $c->get(LoggerInterface::class),
            $c->get('settings'),
        ),
    ]);

    return $builder->build();
};
