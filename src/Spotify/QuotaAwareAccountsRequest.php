<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\Request;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;

/** Accounts holds are separate from existing Web API holds; neither is reset. */
final class QuotaAwareAccountsRequest extends Request
{
    private const string WAIT_KEY = 'spotify.accounts_wait';

    public function __construct(
        private readonly Psr16Cache $cache,
        private readonly LockFactory $locks,
        private readonly ?Request $transport = null,
    ) {
        parent::__construct();
    }

    /**
     * @param string|array<array-key, mixed> $parameters
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    public function account(string $method, string $uri, string|array $parameters = [], array $headers = []): array
    {
        $hold = $this->cache->get(self::WAIT_KEY);
        if (is_array($hold) && is_int($hold['until'] ?? null) && $hold['until'] > time()) {
            $this->refuse($hold['status'] ?? 503, max(1, $hold['until'] - time()));
        }
        try {
            $result = $this->transport !== null
                ? $this->transport->account($method, $uri, $parameters, $headers)
                : parent::account($method, $uri, $parameters, $headers);
        } catch (SpotifyWebAPIException $error) {
            $response = ($this->transport ?? $this)->getLastResponse();
            $body = $response['body'] ?? null;
            $reason = is_object($body) ? ($body->error ?? null) : (is_array($body) ? ($body['error'] ?? null) : null);
            if ($error->getCode() === 400 && $reason === 'invalid_grant') {
                throw new SpotifyGrantRejectedException();
            }
            if ($error->isRateLimited()) {
                $raw = (string) ($response['headers']['retry-after'] ?? '');
                $seconds = ctype_digit($raw) ? (strlen($raw) > 15 ? PHP_INT_MAX : max(1, (int) $raw)) : 60;
                $this->saveHold($seconds, 429);
            }
            $this->saveHold(60, 503);
        }
        $body = $result['body'] ?? null;
        if (!is_object($body) || !is_string($body->access_token ?? null) || $body->access_token === ''
            || !is_numeric($body->expires_in ?? null) || $body->expires_in <= 0) {
            $this->saveHold(60, 503);
        }

        return $result;
    }

    private function saveHold(int $seconds, int $status): never
    {
        $until = $seconds === PHP_INT_MAX ? PHP_INT_MAX : time() + $seconds;
        $lock = $this->locks->createLock('spotify-accounts-wait');
        $lock->acquire(true);
        try {
            $prior = $this->cache->get(self::WAIT_KEY);
            if (is_array($prior) && is_int($prior['until'] ?? null) && $prior['until'] > $until) {
                $until = $prior['until'];
                $status = $prior['status'] ?? 503;
            }
            $this->cache->set(self::WAIT_KEY, ['until' => $until, 'status' => $status], $until === PHP_INT_MAX ? null : max(1, $until - time()));
        } finally {
            $lock->release();
        }
        $this->refuse($status, max(1, $until - time()));
    }

    private function refuse(int $status, int $seconds): never
    {
        if ($status === 429) {
            throw new SpotifyWaitException($seconds);
        }
        throw new SpotifyAuthorizationUnavailableException($seconds);
    }
}
