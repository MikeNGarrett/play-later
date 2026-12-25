<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\Request;
use SpotifyWebAPI\Session;
use SpotifyWebAPI\SpotifyWebAPI;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;

/**
 * Builds configured Spotify SDK objects so services never construct them inline.
 */
final class ClientFactory
{
    private readonly QuotaAwareAccountsRequest $accountsRequest;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly Psr16Cache $cache,
        private readonly LockFactory $locks,
        ?Request $accountsTransport = null,
        private readonly ?Request $apiTransport = null,
    ) {
        $this->accountsRequest = new QuotaAwareAccountsRequest($cache, $locks, $accountsTransport);
    }

    public function makeSession(): Session
    {
        return new Session($this->clientId, $this->clientSecret, $this->redirectUri, $this->accountsRequest);
    }

    public function makeApi(?string $accessToken = null): SpotifyWebAPI
    {
        $api = new QuotaAwareSpotifyApi($this->cache, $this->locks, $this->apiTransport);

        if ($accessToken !== null && $accessToken !== '') {
            $api->setAccessToken($accessToken);
        }

        return $api;
    }
}
