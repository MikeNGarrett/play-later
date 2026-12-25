<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\SpotifyWebAPIException;

final class SpotifyWaitException extends SpotifyWebAPIException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Spotify is temporarily unavailable. Try again later.', 429);
    }
}
