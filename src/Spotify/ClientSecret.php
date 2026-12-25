<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use PlayLater\Support\ProtectedSecret;

/** Read only when a Spotify session is needed. Keep the value out of shared settings. */
final class ClientSecret
{
    public static function read(): string
    {
        try {
            $value = ProtectedSecret::read('SPOTIFY_CLIENT_SECRET');
        } catch (\RuntimeException) {
            throw new SpotifyAuthorizationUnavailableException();
        }

        if (!preg_match('/\A[!-~]+\z/', $value)) {
            throw new SpotifyAuthorizationUnavailableException();
        }

        return $value;
    }
}
