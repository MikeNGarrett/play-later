<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\Session;
use SpotifyWebAPI\SpotifyWebAPI;

/**
 * Builds configured Spotify SDK objects so services never construct them inline.
 */
final class ClientFactory
{
    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
    ) {}

    public function makeSession(): Session
    {
        return new Session($this->clientId, $this->clientSecret, $this->redirectUri);
    }

    public function makeApi(?string $accessToken = null): SpotifyWebAPI
    {
        $api = new SpotifyWebAPI([
            'auto_retry' => true,
        ]);

        if ($accessToken !== null && $accessToken !== '') {
            $api->setAccessToken($accessToken);
        }

        return $api;
    }
}
