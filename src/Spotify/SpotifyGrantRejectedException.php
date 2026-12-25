<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use SpotifyWebAPI\SpotifyWebAPIException;

final class SpotifyGrantRejectedException extends SpotifyWebAPIException
{
    public function __construct()
    {
        parent::__construct('Spotify rejected the authorization grant. Reconnect to continue.', 401);
    }
}
