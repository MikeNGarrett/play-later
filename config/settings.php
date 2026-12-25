<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

$root = dirname(__DIR__);

if (is_file($root . '/.env')) {
    try {
        (new Dotenv())->usePutenv(false)->loadEnv($root . '/.env');
    } catch (\Symfony\Component\Dotenv\Exception\ExceptionInterface) {
        // Dotenv format errors can include adjacent lines of the secret file.
        throw new RuntimeException('Unable to load the application environment.');
    }
}

$env = static fn(string $key, ?string $default = null): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? $default;

return [
    'root' => $root,
    'env' => $env('APP_ENV', 'prod'),
    'debug' => $env('APP_ENV', 'prod') !== 'prod' && filter_var($env('APP_DEBUG', '0'), FILTER_VALIDATE_BOOL),
    'url' => rtrim((string) $env('APP_URL', 'https://play-later.com'), '/'),
    'timezone' => $env('APP_TIMEZONE', 'America/New_York'),
    'db' => [
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => (int) $env('DB_PORT', '3306'),
        'name' => $env('DB_NAME', 'play_later'),
        'user' => $env('DB_USER', 'play_later'),
        'pass' => $env('DB_PASS', ''),
    ],
    'spotify' => [
        'client_id' => $env('SPOTIFY_CLIENT_ID', ''),
        'redirect_uri' => $env('SPOTIFY_REDIRECT_URI', 'https://play-later.com/spotify/'),
        'scopes' => [
            'playlist-read-private',
            'playlist-read-collaborative',
            'playlist-modify-private',
            'playlist-modify-public',
        ],
        'playlist_name' => 'Play Later',
    ],
    'ga_measurement_id' => $env('GA_MEASUREMENT_ID', ''),
    'session_name' => $env('SESSION_NAME', 'pl_session'),
    'healthchecks' => [
        'ingest' => $env('HEALTHCHECKS_INGEST_URL', ''),
        'enrich' => $env('HEALTHCHECKS_ENRICH_URL', ''),
        'popularity' => $env('HEALTHCHECKS_POPULARITY_URL', ''),
        'backup' => $env('HEALTHCHECKS_BACKUP_URL', ''),
    ],
    'var_dir' => $root . '/var',
];
