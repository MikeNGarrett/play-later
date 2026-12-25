<?php

declare(strict_types=1);

use PlayLater\Support\ProtectedSecret;

$settings = require __DIR__ . '/config/settings.php';

return [
    'paths' => [
        'migrations' => '%%PHINX_CONFIG_DIR%%/db/migrations',
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'app',
        'app' => [
            'adapter' => 'mysql',
            'host' => $settings['db']['host'],
            'port' => $settings['db']['port'],
            'name' => $settings['db']['name'],
            'user' => $settings['db']['user'],
            'pass' => ProtectedSecret::read('DB_PASS'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
];
