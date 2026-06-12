<?php

declare(strict_types=1);

namespace PlayLater\Action\Auth;

use PlayLater\Spotify\AuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /logout — clears the Spotify session and returns home.
 */
final class LogoutAction
{
    public function __construct(
        private readonly AuthService $auth,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->auth->logout();

        return $response->withStatus(302)->withHeader('Location', '/');
    }
}
