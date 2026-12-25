<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use Psr\Log\LoggerInterface;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;

/**
 * User-facing OAuth (authorization code + PKCE) backed by plain $_SESSION.
 *
 * Session keys:
 * - $_SESSION['spotify'] = ['access_token' => string, 'refresh_token' => string, 'expires_at' => int]
 * - $_SESSION['user']    = ['id' => string, 'display_name' => string]
 * - $_SESSION['oauth_state'] / $_SESSION['oauth_verifier'] (transient during the round-trip)
 */
final class AuthService
{
    private const int REFRESH_LEEWAY = 60;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly array $scopes,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Build the Spotify authorize URL, stashing state + PKCE verifier in the session.
     */
    public function authorizeUrl(): string
    {
        $session = $this->clientFactory->makeSession();

        $state = $session->generateState();
        $verifier = $session->generateCodeVerifier();

        $_SESSION['oauth_state'] = $state;
        $_SESSION['oauth_verifier'] = $verifier;

        return $session->getAuthorizeUrl([
            'scope' => $this->scopes,
            'state' => $state,
            'code_challenge' => $session->generateCodeChallenge($verifier),
        ]);
    }

    /**
     * Complete the OAuth round-trip: validate state, exchange the code, load the user.
     */
    public function handleCallback(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $state): bool
    {
        $expectedState = $_SESSION['oauth_state'] ?? null;
        $verifier = $_SESSION['oauth_verifier'] ?? null;
        unset($_SESSION['oauth_state'], $_SESSION['oauth_verifier']);

        if (!is_string($expectedState) || $expectedState === '' || !hash_equals($expectedState, $state)) {
            $this->logger->warning('Spotify OAuth callback rejected: state mismatch.');

            return false;
        }

        if (!is_string($verifier) || $verifier === '') {
            $this->logger->warning('Spotify OAuth callback rejected: missing PKCE verifier.');

            return false;
        }

        $session = $this->clientFactory->makeSession();

        try {
            if (!$session->requestAccessToken($code, $verifier)) {
                $this->logger->warning('Spotify OAuth token exchange returned no token.');

                return false;
            }

            $api = $this->clientFactory->makeApi($session->getAccessToken());
            $me = $api->me();

            if (!is_object($me) || !isset($me->id)) {
                $this->logger->warning('Spotify /me returned an unexpected payload.');

                return false;
            }
        } catch (SpotifyWebAPIException $e) {
            // 403 here typically means the account is not on the dev-mode allowlist.
            $this->logger->warning('Spotify OAuth callback failed.', [
                'status' => $e->getCode(),
            ]);

            return false;
        }

        session_regenerate_id(true);

        $_SESSION['spotify'] = [
            'access_token' => $session->getAccessToken(),
            'refresh_token' => $session->getRefreshToken(),
            'expires_at' => $session->getTokenExpiration(),
        ];
        $_SESSION['user'] = [
            'id' => (string) $me->id,
            'display_name' => (string) ($me->display_name ?? $me->id),
        ];

        return true;
    }

    public function isLoggedIn(): bool
    {
        return isset($_SESSION['spotify']['access_token'], $_SESSION['user']['id']);
    }

    /**
     * @return array{id: string, display_name: string}|null
     */
    public function user(): ?array
    {
        $user = $_SESSION['user'] ?? null;

        if (!is_array($user) || !isset($user['id'], $user['display_name'])) {
            return null;
        }

        return ['id' => (string) $user['id'], 'display_name' => (string) $user['display_name']];
    }

    /**
     * API client acting as the logged-in user, refreshing the token when needed.
     * Returns null when logged out or the grant is rejected; temporary failures retain the session.
     */
    public function api(): ?SpotifyWebAPI
    {
        if (!$this->isLoggedIn()) {
            return null;
        }

        $tokens = $_SESSION['spotify'];

        if (((int) $tokens['expires_at']) - self::REFRESH_LEEWAY < time()) {
            $tokens = $this->refreshTokens((string) ($tokens['refresh_token'] ?? ''));

            if ($tokens === null) {
                return null;
            }
        }

        return $this->clientFactory->makeApi((string) $tokens['access_token']);
    }

    public function logout(): void
    {
        unset($_SESSION['spotify'], $_SESSION['user'], $_SESSION['oauth_state'], $_SESSION['oauth_verifier']);
        session_regenerate_id(true);
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_at: int}|null
     */
    private function refreshTokens(#[\SensitiveParameter] string $refreshToken): ?array
    {
        if ($refreshToken === '') {
            $this->clearAuthSession();

            return null;
        }

        $session = $this->clientFactory->makeSession();

        try {
            if (!$session->refreshAccessToken($refreshToken)) {
                throw new SpotifyAuthorizationUnavailableException();
            }
        } catch (SpotifyGrantRejectedException $e) {
            $this->logger->info('Spotify rejected the refresh grant; reconnection is required.');
            $this->clearAuthSession();

            return null;
        } catch (SpotifyWebAPIException $e) {
            // Never discard a valid refresh credential for an outage, refusal,
            // malformed response or client configuration error. No raw body logs.
            $this->logger->info('Spotify authorization unavailable; connection retained.', ['status' => $e->getCode()]);
            if ($e instanceof SpotifyWaitException || $e instanceof SpotifyAuthorizationUnavailableException) {
                throw $e;
            }
            throw new SpotifyAuthorizationUnavailableException();
        }

        // Spotify may rotate the refresh token; persist whatever came back.
        $tokens = [
            'access_token' => $session->getAccessToken(),
            'refresh_token' => $session->getRefreshToken() !== '' ? $session->getRefreshToken() : $refreshToken,
            'expires_at' => $session->getTokenExpiration(),
        ];

        $_SESSION['spotify'] = $tokens;

        return $tokens;
    }

    private function clearAuthSession(): void
    {
        unset($_SESSION['spotify'], $_SESSION['user']);
    }
}
