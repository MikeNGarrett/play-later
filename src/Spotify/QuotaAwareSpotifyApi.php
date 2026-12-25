<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\Request;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;

/** Shared app-local provider hold, not a claim about Spotify's quota buckets. */
final class QuotaAwareSpotifyApi extends SpotifyWebAPI
{
    private const string WAIT_KEY = 'spotify.provider_wait';

    public function __construct(
        private readonly Psr16Cache $cache,
        private readonly LockFactory $locks,
        ?Request $transport = null,
    ) {
        parent::__construct(['auto_retry' => false], null, $transport);
    }

    /**
     * @param string|array<array-key, mixed> $parameters
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    protected function sendRequest(
        string $method,
        string $uri,
        string|array $parameters = [],
        array $headers = [],
    ): array {
        $until = $this->cache->get(self::WAIT_KEY, 0);
        if (is_int($until) && $until > time()) {
            throw new SpotifyWaitException(max(1, $until - time()));
        }

        try {
            return parent::sendRequest($method, $uri, $parameters, $headers);
        } catch (SpotifyWebAPIException $error) {
            if (!$error->isRateLimited()) {
                throw $error;
            }
            $raw = (string) ($this->request->getLastResponse()['headers']['retry-after'] ?? '');
            // No one-hour/day clamp. An unrepresentable valid delay fails closed.
            $seconds = ctype_digit($raw) ? (strlen($raw) > 15 ? PHP_INT_MAX : (int) $raw) : 60;
            $deadline = $seconds === PHP_INT_MAX ? PHP_INT_MAX : time() + max(1, $seconds);
            $lock = $this->locks->createLock('spotify-provider-wait');
            $lock->acquire(true);
            try {
                $previous = $this->cache->get(self::WAIT_KEY, 0);
                $deadline = max($deadline, is_int($previous) ? $previous : 0);
                $this->cache->set(self::WAIT_KEY, $deadline, $deadline === PHP_INT_MAX ? null : max(1, $deadline - time()));
            } finally {
                $lock->release();
            }
            throw new SpotifyWaitException(max(1, $deadline - time()));
        }
    }
}
