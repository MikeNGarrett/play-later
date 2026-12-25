<?php

declare(strict_types=1);

namespace PlayLater\Action\Playlist;

use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\PlaylistService;
use PlayLater\Spotify\SpotifyAuthorizationUnavailableException;
use PlayLater\Spotify\SpotifyWaitException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use SpotifyWebAPI\SpotifyWebAPIException;

/**
 * POST /playlist/add — JSON API.
 *
 * Request body: {album_id: string, csrf_name: string, csrf_value: string}
 * Responses:
 * - 200 {ok:true, already:bool, message:'Added Album to "Play Later" Playlist', playlist_url:string}
 * - 400 {ok:false, error:'invalid_album'}
 * - 401 {ok:false, error:'auth'}
 * - 429 {ok:false, error:'spotify_wait'} with Retry-After
 * - 502 {ok:false, error:'spotify'}
 */
final class AddAlbumAction
{
    private const string ALBUM_ID_PATTERN = '/^[0-9A-Za-z]{22}$/';
    private const string SUCCESS_MESSAGE = 'Added Album to "Play Later" Playlist';

    public function __construct(
        private readonly AuthService $auth,
        private readonly PlaylistService $playlist,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $albumId = $body['album_id'] ?? null;

        if (!is_string($albumId) || preg_match(self::ALBUM_ID_PATTERN, $albumId) !== 1) {
            return $this->json($response, 400, ['ok' => false, 'error' => 'invalid_album']);
        }

        $user = $this->auth->user();
        try {
            if ($this->auth->api() === null) {
                return $this->json($response, 401, ['ok' => false, 'error' => 'auth']);
            }

            if ($user === null) {
                return $this->json($response, 401, ['ok' => false, 'error' => 'auth']);
            }

            $result = $this->playlist->addAlbum($user['id'], $albumId);
        } catch (SpotifyWaitException $e) {
            return $this->json($response, 429, ['ok' => false, 'error' => 'spotify_wait'])
                ->withHeader('Retry-After', (string) $e->retryAfter);
        } catch (SpotifyAuthorizationUnavailableException $e) {
            return $this->json($response, 503, ['ok' => false, 'error' => 'spotify_temporary'])
                ->withHeader('Retry-After', (string) $e->retryAfter);
        } catch (SpotifyWebAPIException $e) {
            $this->logger->error('Spotify error while adding album to playlist.', [
                'album_id' => $albumId,
                'user_id' => $user['id'] ?? null,
                'status' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);

            return $this->json($response, 502, ['ok' => false, 'error' => 'spotify']);
        }

        if ($result['ok']) {
            return $this->json($response, 200, [
                'ok' => true,
                'already' => $result['already'] ?? false,
                'message' => self::SUCCESS_MESSAGE,
                'playlist_url' => $result['playlist_url'] ?? null,
            ]);
        }

        $error = $result['error'] ?? 'spotify';

        return match ($error) {
            'auth' => $this->json($response, 401, ['ok' => false, 'error' => 'auth']),
            'invalid_album' => $this->json($response, 400, ['ok' => false, 'error' => 'invalid_album']),
            default => $this->json($response, 502, ['ok' => false, 'error' => 'spotify']),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(ResponseInterface $response, int $status, array $payload): ResponseInterface
    {
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
