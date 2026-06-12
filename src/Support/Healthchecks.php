<?php

declare(strict_types=1);

namespace PlayLater\Support;

/**
 * Tiny healthchecks.io ping client. Monitoring must never break the job:
 * every method swallows all errors and no-ops on an empty URL.
 */
final class Healthchecks
{
    private const TIMEOUT_SECONDS = 5;

    public function start(string $url): void
    {
        if ($url === '') {
            return;
        }

        $this->ping(rtrim($url, '/') . '/start');
    }

    public function success(string $url, string $payload = ''): void
    {
        if ($url === '') {
            return;
        }

        $this->ping(rtrim($url, '/'), $payload);
    }

    public function fail(string $url, string $payload = ''): void
    {
        if ($url === '') {
            return;
        }

        $this->ping(rtrim($url, '/') . '/fail', $payload);
    }

    private function ping(string $url, string $payload = ''): void
    {
        try {
            $ch = curl_init($url);
            if ($ch === false) {
                return;
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_USERAGENT => 'play-later/2.0',
            ]);

            @curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable) {
            // Never let monitoring break the job.
        }
    }
}
