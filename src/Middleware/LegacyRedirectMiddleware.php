<?php

declare(strict_types=1);

namespace PlayLater\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Exact-path 301s for legacy PHP entry points and missing trailing slashes.
 * Runs before routing; preserves the query string on redirect.
 */
final class LegacyRedirectMiddleware implements MiddlewareInterface
{
    private const REDIRECTS = [
        // Legacy PHP entry points.
        '/home.php' => '/',
        '/all.php' => '/music-bin/',
        '/single.php' => '/',
        '/date.php' => '/',
        // Canonical trailing slashes.
        '/music-bin' => '/music-bin/',
        '/bin' => '/bin/',
        '/spotify' => '/spotify/',
        '/2016' => '/2016/',
    ];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $target = self::REDIRECTS[$path] ?? null;

        if ($target === null) {
            return $handler->handle($request);
        }

        $query = $request->getUri()->getQuery();

        if ($query !== '') {
            $target .= '?' . $query;
        }

        return (new Response(301))->withHeader('Location', $target);
    }
}
