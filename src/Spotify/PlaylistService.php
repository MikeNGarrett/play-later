<?php

declare(strict_types=1);

namespace PlayLater\Spotify;

use Psr\Log\LoggerInterface;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Manages the user's "Play Later" playlist: membership lookups and album adds.
 */
final class PlaylistService
{
    private const int ALBUM_SET_TTL = 900;          // 15 minutes
    private const int PLAYLIST_ID_TTL = 2_592_000;  // 30 days
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 100;
    private const int ADD_CHUNK_SIZE = 100;

    public function __construct(
        private readonly AuthService $auth,
        private readonly Psr16Cache $cache,
        private readonly LoggerInterface $logger,
        private readonly string $playlistName,
    ) {}

    /**
     * Set of album IDs already in the user's playlist, keyed for O(1) lookups.
     *
     * @return array<string, true>
     */
    public function albumIdSet(string $userId): array
    {
        $cacheKey = $this->albumSetCacheKey($userId);

        $cached = $this->cache->get($cacheKey);
        if (is_array($cached)) {
            /** @var array<string, true> $cached */
            return $cached;
        }

        $api = $this->auth->api();
        if ($api === null) {
            return [];
        }

        $playlistId = $this->resolvePlaylistId($userId);

        $set = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = $api->getPlaylistItems($playlistId, [
                'fields' => 'items(track(album(id))),next',
                'limit' => self::PAGE_SIZE,
                'offset' => $offset,
            ]);

            foreach ($body->items ?? [] as $item) {
                $albumId = $item->track->album->id ?? null;
                if (is_string($albumId) && $albumId !== '') {
                    $set[$albumId] = true;
                }
            }

            if (empty($body->next)) {
                break;
            }

            $offset += self::PAGE_SIZE;
        }

        $this->cache->set($cacheKey, $set, self::ALBUM_SET_TTL);

        return $set;
    }

    /**
     * Find (or create) the user's "Play Later" playlist and return its ID.
     */
    public function resolvePlaylistId(string $userId): string
    {
        $cacheKey = $this->cacheKey($userId, 'playlist_id');

        $cached = $this->cache->get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $api = $this->requireApi();

        $best = null;
        $bestTracks = -1;
        $offset = 0;

        do {
            $body = $api->getMyPlaylists(['limit' => 50, 'offset' => $offset]);

            foreach ($body->items ?? [] as $playlist) {
                if ($playlist === null) {
                    continue;
                }

                $ownerId = $playlist->owner->id ?? null;
                if ($playlist->name === $this->playlistName && $ownerId === $userId) {
                    $tracks = (int) ($playlist->tracks->total ?? 0);
                    if ($tracks > $bestTracks) {
                        $bestTracks = $tracks;
                        $best = (string) $playlist->id;
                    }
                }
            }

            $offset += 50;
        } while (!empty($body->next));

        if ($best === null) {
            $created = $api->createPlaylist($userId, [
                'name' => $this->playlistName,
                'public' => true,
            ]);

            if (!is_object($created) || !isset($created->id)) {
                throw new SpotifyWebAPIException('Spotify createPlaylist returned an unexpected payload.', 502);
            }

            $best = (string) $created->id;
            $this->logger->info('Created "Play Later" playlist.', ['playlist_id' => $best, 'user_id' => $userId]);
        }

        $this->cache->set($cacheKey, $best, self::PLAYLIST_ID_TTL);

        return $best;
    }

    public function playlistUrl(string $userId): string
    {
        return sprintf('https://open.spotify.com/playlist/%s', $this->resolvePlaylistId($userId));
    }

    /**
     * Add every track of an album to the user's playlist.
     *
     * @return array{ok: bool, already?: bool, error?: string, playlist_url?: string}
     */
    public function addAlbum(string $userId, string $albumId): array
    {
        $set = $this->albumIdSet($userId);
        $playlistUrl = $this->playlistUrl($userId);

        if (isset($set[$albumId])) {
            return ['ok' => true, 'already' => true, 'playlist_url' => $playlistUrl];
        }

        $api = $this->auth->api();
        if ($api === null) {
            return ['ok' => false, 'error' => 'auth'];
        }

        try {
            $album = $api->getAlbum($albumId);
        } catch (SpotifyWebAPIException $e) {
            if ($e->getCode() === 404) {
                return ['ok' => false, 'error' => 'invalid_album'];
            }

            throw $e;
        }

        $trackUris = $this->collectTrackUris($api, $album, $albumId);

        if ($trackUris === []) {
            $this->logger->warning('Album has no tracks to add.', ['album_id' => $albumId]);

            return ['ok' => false, 'error' => 'invalid_album'];
        }

        $playlistId = $this->resolvePlaylistId($userId);

        foreach (array_chunk($trackUris, self::ADD_CHUNK_SIZE) as $chunk) {
            $api->addPlaylistItems($playlistId, $chunk);
        }

        // Keep the cached membership set warm instead of invalidating it.
        $set[$albumId] = true;
        $this->cache->set($this->albumSetCacheKey($userId), $set, self::ALBUM_SET_TTL);

        return ['ok' => true, 'already' => false, 'playlist_url' => $playlistUrl];
    }

    /**
     * @return list<string>
     */
    private function collectTrackUris(SpotifyWebAPI $api, object $album, string $albumId): array
    {
        $uris = [];

        foreach ($album->tracks->items ?? [] as $track) {
            if (isset($track->uri)) {
                $uris[] = (string) $track->uri;
            }
        }

        // Albums longer than the embedded page (50 tracks) need explicit paging.
        $next = $album->tracks->next ?? null;
        $offset = count($uris);

        while ($next !== null) {
            $page = $api->getAlbumTracks($albumId, ['limit' => 50, 'offset' => $offset]);

            foreach ($page->items ?? [] as $track) {
                if (isset($track->uri)) {
                    $uris[] = (string) $track->uri;
                }
            }

            $next = $page->next ?? null;
            $offset = count($uris);
        }

        return $uris;
    }

    private function requireApi(): SpotifyWebAPI
    {
        $api = $this->auth->api();

        if ($api === null) {
            throw new SpotifyWebAPIException('No authenticated Spotify session available.', 401);
        }

        return $api;
    }

    private function albumSetCacheKey(string $userId): string
    {
        return $this->cacheKey($userId, 'playlist_albums');
    }

    private function cacheKey(string $userId, string $suffix): string
    {
        // PSR-16 reserves {}()/\@: in keys; Spotify user IDs may contain them.
        $safeUserId = preg_replace('#[{}()/\\\\@:]#', '_', $userId) ?? $userId;

        return sprintf('user.%s.%s', $safeUserId, $suffix);
    }
}
