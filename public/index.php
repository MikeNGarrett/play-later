<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$settings = require dirname(__DIR__) . '/config/settings.php';

date_default_timezone_set($settings['timezone']);

$container = (require dirname(__DIR__) . '/config/container.php')($settings);

Slim\Factory\AppFactory::setContainer($container);
$app = Slim\Factory\AppFactory::create();

(require dirname(__DIR__) . '/config/middleware.php')($app, $container);
(require dirname(__DIR__) . '/config/routes.php')($app);

$app->run();
