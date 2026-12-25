<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

/** Read only when a Spotify session is needed. Keep the value out of shared settings. */
final class ClientSecret
{
    public static function read(): string
    {
        $value = $_ENV['SPOTIFY_CLIENT_SECRET'] ?? $_SERVER['SPOTIFY_CLIENT_SECRET'] ?? '';
        $path = $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] ?? $_SERVER['SPOTIFY_CLIENT_SECRET_FILE'] ?? '';

        if ($path !== '') {
            // Never silently fall back to a stale credential during rotation.
            if ($value !== '' || !str_starts_with($path, '/') || str_contains($path, "\0")) {
                throw new SpotifyAuthorizationUnavailableException();
            }

            $file = @realpath($path);
            if ($file === false || str_starts_with($file, dirname(__DIR__, 2) . '/') || !@is_file($file)) {
                throw new SpotifyAuthorizationUnavailableException();
            }

            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw new SpotifyAuthorizationUnavailableException();
            }

            try {
                $mode = fstat($handle)['mode'] ?? 0;
                // Validate the opened file, including its type and read permissions.
                if (($mode & 0170000) !== 0100000 || !in_array($mode & 0777, [0400, 0440, 0600, 0640], true)) {
                    throw new SpotifyAuthorizationUnavailableException();
                }
                $contents = @stream_get_contents($handle, 4099);
            } finally {
                fclose($handle);
            }
            if ($contents === false) {
                throw new SpotifyAuthorizationUnavailableException();
            }
            $value = preg_replace('/\r?\n\z/', '', $contents);
        }

        if (!is_string($value) || !preg_match('/\A[!-~]{1,4096}\z/', $value)) {
            throw new SpotifyAuthorizationUnavailableException();
        }

        return $value;
    }
}
