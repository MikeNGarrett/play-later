<?php

declare(strict_types=1);

namespace PlayLater\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    private const CSP = "default-src 'self'; "
        . 'img-src \'self\' https://i.scdn.co https://coverartarchive.org https://archive.org https://*.archive.org data:; '
        . 'style-src \'self\' https://fonts.googleapis.com; '
        . 'font-src https://fonts.gstatic.com; '
        . 'script-src \'self\' https://www.googletagmanager.com; '
        . 'connect-src \'self\' https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com; '
        . "frame-ancestors 'none'; "
        . "base-uri 'self'; "
        . 'form-action \'self\' https://accounts.spotify.com';

    public function __construct(
        private readonly bool $prod,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request)
            ->withHeader('Content-Security-Policy', self::CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($this->prod) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
