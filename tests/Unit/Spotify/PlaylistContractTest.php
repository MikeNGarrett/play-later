<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Spotify;

use PHPUnit\Framework\TestCase;
use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\ClientFactory;
use PlayLater\Spotify\PlaylistService;
use Psr\Log\NullLogger;
use SpotifyWebAPI\Request;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class PlaylistContractTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }
    /** @return array{PlaylistService, Psr16Cache} */
    private function fixture(Request $request): array
    {
        $_SESSION = ['spotify' => ['access_token' => 'synthetic', 'refresh_token' => 'synthetic', 'expires_at' => time() + 3600], 'user' => ['id' => 'fixture-owner', 'display_name' => 'Fixture']];
        $cache = new Psr16Cache(new ArrayAdapter());
        $accounts = $this->createMock(Request::class);
        $accounts->expects(self::never())->method('account');
        $factory = new ClientFactory('fixture', static fn(): string => 'fixture', 'https://example.test', $cache, new LockFactory(new FlockStore(sys_get_temp_dir())), $accounts, $request);
        $auth = new AuthService($factory, [], new NullLogger());
        return [new PlaylistService($auth, $cache, new NullLogger(), 'Play Later'), $cache];
    }
    public function testBothItemShapesAndPaginationRecognizeExistingAlbumWithoutAnyWrite(): void
    {
        $a = str_repeat('a', 22);
        $b = str_repeat('b', 22);
        $playlist = str_repeat('p', 22);
        $calls = [];
        $request = $this->createMock(Request::class);
        $request->method('api')->willReturnCallback(function ($method, $uri, $parameters) use ($a, $b, $playlist, &$calls) {
            self::assertSame('GET', $method, 'Recognized albums must never trigger writes');
            $calls[] = [$uri, $parameters['offset'] ?? 0];
            if ($uri === '/v1/me/playlists') {
                return ['body' => (object) ['items' => [(object) ['id' => $playlist, 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 51]]], 'next' => null]];
            }
            self::assertSame('/v1/playlists/' . $playlist . '/items', $uri);
            self::assertSame('items,next', $parameters['fields']);
            self::assertSame(50, $parameters['limit']);
            $offset = $parameters['offset'];
            return ['body' => (object) ['items' => $offset === 0
                ? [(object) ['track' => (object) ['album' => (object) ['id' => $a]]], null, (object) ['item' => null], (object) ['item' => (object) ['type' => 'episode']], (object) ['is_local' => true, 'item' => (object) ['type' => 'track']]]
                : [(object) ['item' => (object) ['album' => (object) ['id' => $b]]]], 'next' => $offset === 0 ? 'synthetic-next' : null]];
        });
        [$service] = $this->fixture($request);
        self::assertSame([$a => true, $b => true], $service->albumIdSet('fixture-owner'));
        self::assertTrue($service->addAlbum('fixture-owner', $b)['already']);
        self::assertCount(3, $calls);
        self::assertSame([0, 0, 50], array_column($calls, 1));
    }
    public function testOwnedPlaylistSelectionAcceptsBothTotalShapesAndIgnoresOtherOwners(): void
    {
        $request = $this->createMock(Request::class);
        $request->expects(self::once())->method('api')->willReturn(['body' => (object) ['items' => [
            (object) ['id' => str_repeat('x', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'other-owner'], 'items' => (object) ['total' => 999]],
            (object) ['id' => str_repeat('a', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'tracks' => (object) ['total' => 1]],
            (object) ['id' => str_repeat('b', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 2]],
        ], 'next' => null]]);
        [$service] = $this->fixture($request);
        self::assertSame(str_repeat('b', 22), $service->resolvePlaylistId('fixture-owner'));
    }
    public function testTruncatedMembershipIsNeverCachedOrUsedForAddingTracks(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('api')->willReturnCallback(function ($method, $uri) {
            self::assertSame('GET', $method);
            if ($uri === '/v1/me/playlists') {
                return ['body' => (object) ['items' => [(object) ['id' => str_repeat('p', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 1]]], 'next' => null]];
            }
            return ['body' => (object) ['items' => [], 'next' => 'synthetic-more']];
        });
        [$service, $cache] = $this->fixture($request);
        try {
            $service->addAlbum('fixture-owner', str_repeat('a', 22));
            self::fail('An incomplete scan must not add tracks');
        } catch (SpotifyWebAPIException $e) {
            self::assertSame(502, $e->getCode());
            self::assertFalse($cache->has('user.fixture-owner.playlist_albums_v2'));
        }
    }
    public function testMalformedPlaylistSearchCannotCreateAPlaylist(): void
    {
        $request = $this->createMock(Request::class);
        $request->expects(self::once())->method('api')->with('GET')->willReturn(['body' => (object) ['unexpected' => true]]);
        [$service] = $this->fixture($request);
        $this->expectException(SpotifyWebAPIException::class);
        $service->resolvePlaylistId('fixture-owner');
    }

    public function testMalformedMembershipDoesNotCacheAnEmptySetOrWrite(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('api')->willReturnCallback(function ($method, $uri) {
            self::assertSame('GET', $method);
            if ($uri === '/v1/me/playlists') {
                return ['body' => (object) ['items' => [(object) ['id' => str_repeat('p', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 1]]], 'next' => null]];
            }
            return ['body' => (object) ['unexpected' => true]];
        });
        [$service, $cache] = $this->fixture($request);
        try {
            $service->addAlbum('fixture-owner', str_repeat('a', 22));
            self::fail('Malformed membership must not permit writes');
        } catch (SpotifyWebAPIException $e) {
            self::assertSame(502, $e->getCode());
            self::assertFalse($cache->has('user.fixture-owner.playlist_albums_v2'));
        }
    }

    public function testUnknownDirectoryShapesNeverAuthorizePlaylistCreation(): void
    {
        $cases = [
            (object) ['items' => []],
            (object) ['items' => [], 'next' => false],
            (object) ['items' => ['malformed'], 'next' => null],
            (object) ['items' => [(object) ['name' => 'Play Later']], 'next' => null],
            (object) ['items' => [(object) ['id' => str_repeat('p', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner']]], 'next' => null],
        ];
        foreach ($cases as $body) {
            $request = $this->createMock(Request::class);
            $request->expects(self::once())->method('api')->with('GET')->willReturn(['body' => $body]);
            [$service, $cache] = $this->fixture($request);
            try {
                $service->resolvePlaylistId('fixture-owner');
                self::fail('Unknown directory state must not create');
            } catch (SpotifyWebAPIException $e) {
                self::assertSame(502, $e->getCode());
                self::assertFalse($cache->has('user.fixture-owner.playlist_id'));
            }
        }
    }

    public function testUnknownMembershipShapesNeverAuthorizeTrackAdds(): void
    {
        $cases = [
            (object) ['items' => []],
            (object) ['items' => [], 'next' => false],
            (object) ['items' => [(object) ['unknown' => true]], 'next' => null],
            (object) ['items' => [(object) ['item' => 'malformed']], 'next' => null],
            (object) ['items' => [(object) ['track' => (object) ['type' => 'track', 'album' => (object) ['id' => 'invalid']]]], 'next' => null],
        ];
        foreach ($cases as $body) {
            $request = $this->createMock(Request::class);
            $request->method('api')->willReturnCallback(function ($method, $uri) use ($body) {
                self::assertSame('GET', $method);
                if ($uri === '/v1/me/playlists') {
                    return ['body' => (object) ['items' => [(object) ['id' => str_repeat('p', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 1]]], 'next' => null]];
                }
                return ['body' => $body];
            });
            [$service, $cache] = $this->fixture($request);
            try {
                $service->addAlbum('fixture-owner', str_repeat('a', 22));
                self::fail('Unknown membership state must not add');
            } catch (SpotifyWebAPIException $e) {
                self::assertSame(502, $e->getCode());
                self::assertFalse($cache->has('user.fixture-owner.playlist_albums_v2'));
            }
        }
    }

    public function testValidatedEmptyDirectoryCanStillCreateOnExplicitAddWorkflow(): void
    {
        $methods = [];
        $request = $this->createMock(Request::class);
        $request->method('api')->willReturnCallback(function ($method, $uri) use (&$methods) {
            $methods[] = $method;
            if ($method === 'GET') {
                return ['body' => (object) ['items' => [], 'next' => null]];
            }
            self::assertSame('POST', $method);
            self::assertSame('/v1/me/playlists', $uri);
            return ['body' => (object) ['id' => str_repeat('p', 22)]];
        });
        [$service] = $this->fixture($request);
        self::assertSame(str_repeat('p', 22), $service->resolvePlaylistId('fixture-owner'));
        self::assertSame(['GET', 'POST'], $methods);
    }

    public function testOldParserEmptyCacheCannotCauseDuplicateAlbumAdds(): void
    {
        $request = $this->createMock(Request::class);
        $request->expects(self::exactly(2))->method('api')->willReturnCallback(function ($method, $uri) {
            self::assertSame('GET', $method);
            if ($uri === '/v1/me/playlists') {
                return ['body' => (object) ['items' => [(object) ['id' => str_repeat('p', 22), 'name' => 'Play Later', 'owner' => (object) ['id' => 'fixture-owner'], 'items' => (object) ['total' => 1]]], 'next' => null]];
            }
            return ['body' => (object) ['items' => [(object) ['item' => (object) ['album' => (object) ['id' => str_repeat('a', 22)]]]], 'next' => null]];
        });
        [$service, $cache] = $this->fixture($request);
        $cache->set('user.fixture-owner.playlist_albums', [], 900);
        self::assertTrue($service->addAlbum('fixture-owner', str_repeat('a', 22))['already']);
        self::assertSame([], $cache->get('user.fixture-owner.playlist_albums'));
        self::assertTrue($cache->has('user.fixture-owner.playlist_albums_v2'));
    }

}
