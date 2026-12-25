<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use Psr\Log\LoggerInterface;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Cron-side Spotify client using the client-credentials flow.
 *
 * Retains the existing request pacing. QuotaAwareSpotifyApi persists provider
 * waits across requests and never retries a rate-limited call automatically.
 */
final class SpotifyClient
{
    private const string TOKEN_CACHE_KEY = 'spotify.app_token';
    private const string BATCH_CAP_CACHE_KEY = 'spotify.caps.batch';
    private const int BATCH_CAP_TTL = 86_400; // 24 hours
    private const int BATCH_CHUNK_SIZE = 20;
    private const int THROTTLE_MICROSECONDS = 500_000; // ~2 req/s

    private ?SpotifyWebAPI $api = null;
    private float $lastRequestAt = 0.0;

    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Psr16Cache $cache,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * API client holding a (cached) client-credentials token.
     */
    public function api(): SpotifyWebAPI
    {
        if ($this->api !== null) {
            return $this->api;
        }

        $token = $this->cache->get(self::TOKEN_CACHE_KEY);

        if (!is_string($token) || $token === '') {
            $session = $this->clientFactory->makeSession();

            if (!$session->requestCredentialsToken()) {
                throw new SpotifyWebAPIException('Could not obtain a client-credentials token.', 401);
            }

            $token = $session->getAccessToken();
            $ttl = max(60, $session->getTokenExpiration() - time() - 60);
            $this->cache->set(self::TOKEN_CACHE_KEY, $token, $ttl);
        }

        return $this->api = $this->clientFactory->makeApi($token);
    }

    /**
     * Search new releases via the `tag:new` album query.
     */
    public function searchTagNew(int $limit, int $offset): object
    {
        $this->throttle();

        /** @var object */
        return $this->api()->search('tag:new', 'album', [
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * Fetch full album objects, preferring the batch endpoint when available.
     *
     * When the batch endpoint is gated off (403/404/410), the capability is
     * cached as unavailable for 24h and we fall back to per-id fetches.
     *
     * @param list<string> $ids
     * @return list<object>
     */
    public function getAlbumsBatch(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $batchAvailable = $this->cache->get(self::BATCH_CAP_CACHE_KEY, true) !== false;

        $albums = [];
        $remaining = $ids;

        if ($batchAvailable) {
            foreach (array_chunk($remaining, self::BATCH_CHUNK_SIZE) as $index => $chunk) {
                try {
                    $this->throttle();
                    $body = $this->api()->getAlbums($chunk);

                    foreach ($body->albums ?? [] as $album) {
                        if (is_object($album)) {
                            $albums[] = $album;
                        }
                    }
                } catch (SpotifyWebAPIException $e) {
                    if (!in_array($e->getCode(), [403, 404, 410], true)) {
                        throw $e;
                    }

                    $this->logger->warning('Spotify batch albums endpoint unavailable; falling back to per-id fetches.', [
                        'status' => $e->getCode(),
                    ]);
                    $this->cache->set(self::BATCH_CAP_CACHE_KEY, false, self::BATCH_CAP_TTL);

                    // Re-fetch everything from the failed chunk onward, one by one.
                    $remaining = array_merge(...array_slice(
                        array_chunk($remaining, self::BATCH_CHUNK_SIZE),
                        $index,
                    ));

                    return array_merge($albums, $this->getAlbumsOneByOne($remaining));
                }
            }

            return $albums;
        }

        return $this->getAlbumsOneByOne($remaining);
    }

    /**
     * Fetch a single album, or null when Spotify reports it gone (404).
     */
    public function getAlbum(string $id): ?object
    {
        $this->throttle();

        try {
            /** @var object */
            return $this->api()->getAlbum($id);
        } catch (SpotifyWebAPIException $e) {
            if ($e->getCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param list<string> $ids
     * @return list<object>
     */
    private function getAlbumsOneByOne(array $ids): array
    {
        $albums = [];

        foreach ($ids as $id) {
            $album = $this->getAlbum($id);

            if ($album !== null) {
                $albums[] = $album;
            }
        }

        return $albums;
    }

    /**
     * Space requests ~500ms apart so cron jobs stay around 2 req/s.
     */
    private function throttle(): void
    {
        $now = microtime(true);
        $elapsedMicroseconds = (int) (($now - $this->lastRequestAt) * 1_000_000);

        if ($elapsedMicroseconds < self::THROTTLE_MICROSECONDS) {
            usleep(self::THROTTLE_MICROSECONDS - $elapsedMicroseconds);
        }

        $this->lastRequestAt = microtime(true);
    }
}
