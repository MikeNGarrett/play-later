<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\SpotifyWebAPIException;

final class SpotifyAuthorizationUnavailableException extends SpotifyWebAPIException
{
    public function __construct(public readonly int $retryAfter = 60)
    {
        parent::__construct('Spotify authorization is temporarily unavailable. Your connection is retained.', 503);
    }
}
