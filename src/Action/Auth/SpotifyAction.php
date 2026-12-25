<?php

declare(strict_types=1);

namespace PlayLater\Action\Auth;

use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\SpotifyAuthorizationUnavailableException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * GET /spotify/ — both the authorize-start link and the registered redirect URI.
 *
 * - no params           -> 302 to the Spotify authorize URL
 * - ?error=...          -> user denied the dialog; back to home
 * - ?code=...&state=... -> token exchange; home on success, friendly page on failure
 */
final class SpotifyAction
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly Twig $twig,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            return $this->authenticate($request, $response);
        } catch (SpotifyAuthorizationUnavailableException $e) {
            return $this->twig->render($response->withStatus(503)->withHeader('Retry-After', (string) $e->retryAfter), 'error/500.twig');
        }
    }

    private function authenticate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params = $request->getQueryParams();

        if (isset($params['error'])) {
            // User denied the authorization dialog (or Spotify reported an error).
            return $this->redirect($response, '/');
        }

        if (isset($params['code'], $params['state'])) {
            if ($this->auth->handleCallback((string) $params['code'], (string) $params['state'])) {
                return $this->redirect($response, '/');
            }

            return $this->twig->render($response->withStatus(403), 'auth-denied.twig', [
                'page_title' => 'Spotify Login Unavailable',
                'logged_in' => false,
                'user' => null,
                'csrf' => [
                    'name' => $request->getAttribute('csrf_name'),
                    'value' => $request->getAttribute('csrf_value'),
                ],
            ]);
        }

        return $this->redirect($response, $this->auth->authorizeUrl());
    }

    private function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withStatus(302)->withHeader('Location', $location);
    }
}
