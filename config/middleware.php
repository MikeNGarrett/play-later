<?php

declare(strict_types=1);

use PlayLater\Middleware\LegacyRedirectMiddleware;
use PlayLater\Middleware\SecurityHeadersMiddleware;
use PlayLater\Middleware\SessionMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

return static function (App $app, ContainerInterface $container): void {
    $settings = $container->get('settings');

    // Innermost first: routing -> twig -> csrf -> session -> redirects -> headers -> errors.
    $app->addRoutingMiddleware();
    $app->add(TwigMiddleware::createFromContainer($app, Twig::class));
    // Resolved lazily (string name) so the Guard is constructed at request time,
    // after SessionMiddleware has called session_start() — its constructor
    // requires an active session for token storage.
    $app->add(Guard::class);
    $app->addBodyParsingMiddleware(); // must run before Guard so CSRF can read JSON bodies
    $app->add(new SessionMiddleware($settings['session_name'], $settings['var_dir'] . '/sessions', $settings['env'] === 'prod'));
    $app->add(new LegacyRedirectMiddleware());
    $app->add(new SecurityHeadersMiddleware($settings['env'] === 'prod'));

    $errorMiddleware = $app->addErrorMiddleware(
        displayErrorDetails: $settings['debug'],
        logErrors: true,
        logErrorDetails: true,
        logger: $container->get(LoggerInterface::class),
    );

    // Render real 404/500 pages through Twig with correct status codes.
    // NOTE: handlers must NOT be static closures — Slim's CallableResolver
    // rebinds them with Closure::bindTo(), which returns null for statics.
    $errorMiddleware->setErrorHandler(
        [Slim\Exception\HttpNotFoundException::class, Slim\Exception\HttpMethodNotAllowedException::class],
        function ($request) use ($container) {
            $response = (new Slim\Psr7\Factory\ResponseFactory())->createResponse(404);

            return $container->get(Twig::class)->render($response, 'error/404.twig');
        },
    );

    if (!$settings['debug']) {
        $errorMiddleware->setDefaultErrorHandler(
            function ($request, Throwable $exception) use ($container) {
                $container->get(LoggerInterface::class)->error('Request failed.', [
                    'exception' => $exception::class,
                    'code' => $exception->getCode(),
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine(),
                ]);
                $response = (new Slim\Psr7\Factory\ResponseFactory())->createResponse(500);

                return $container->get(Twig::class)->render($response, 'error/500.twig');
            },
        );
    }
};
