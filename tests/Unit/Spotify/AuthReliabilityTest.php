<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Spotify;

use PHPUnit\Framework\TestCase;
use PlayLater\Action\Playlist\AddAlbumAction;
use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\ClientFactory;
use PlayLater\Spotify\PlaylistService;
use PlayLater\Spotify\SpotifyAuthorizationUnavailableException;
use PlayLater\Spotify\SpotifyWaitException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use SpotifyWebAPI\Request;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class AuthReliabilityTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = ['spotify' => ['access_token' => 'synthetic-old', 'refresh_token' => 'synthetic-refresh', 'expires_at' => 0], 'user' => ['id' => 'fixture-owner', 'display_name' => 'Fixture'], 'csrf' => 'preserve'];
    }
    protected function tearDown(): void
    {
        $_SESSION = [];
    }
    /** @return array{AuthService, Psr16Cache, LockFactory} */
    private function fixture(Request $accounts): array
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $locks = new LockFactory(new FlockStore(sys_get_temp_dir()));
        $factory = new ClientFactory('fixture', static fn(): string => 'fixture', 'https://example.test/callback', $cache, $locks, $accounts);
        return [new AuthService($factory, [], new NullLogger()), $cache, $locks];
    }
    public function testRefreshUsesRotatedSecretAndRetainsTheUserGrant(): void
    {
        $secret = 'synthetic-old';
        $cache = new Psr16Cache(new ArrayAdapter());
        $locks = new LockFactory(new FlockStore(sys_get_temp_dir()));
        $accounts = $this->createMock(Request::class);
        $accounts->expects(self::once())->method('account')->willReturnCallback(
            static function ($method, $uri, $params, $headers) {
                self::assertSame('refresh_token', $params['grant_type']);
                self::assertSame('synthetic-refresh', $params['refresh_token']);
                self::assertSame('Basic ' . base64_encode('fixture:synthetic-rotated'), $headers['Authorization']);

                return ['body' => (object) ['access_token' => 'renewed', 'expires_in' => 3600]];
            },
        );
        $factory = new ClientFactory('fixture', static function () use (&$secret): string {
            return $secret;
        }, 'https://example.test/callback', $cache, $locks, $accounts);
        $auth = new AuthService($factory, [], new NullLogger());
        $secret = 'synthetic-rotated';
        self::assertNotNull($auth->api());
        self::assertSame('renewed', $_SESSION['spotify']['access_token']);
        self::assertSame('synthetic-refresh', $_SESSION['spotify']['refresh_token']);
    }

    public function testCallbackNeverLogsProviderBody(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $locks = new LockFactory(new FlockStore(sys_get_temp_dir()));
        $accounts = $this->createMock(Request::class);
        $accounts->method('account')->willReturn(['body' => (object) ['access_token' => 'synthetic', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600]]);
        $api = $this->createMock(Request::class);
        $api->expects(self::once())->method('api')->willThrowException(new SpotifyWebAPIException('private provider detail', 403));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Spotify OAuth callback failed.', ['status' => 403]);
        $factory = new ClientFactory('fixture', static fn(): string => 'fixture', 'https://example.test/callback', $cache, $locks, $accounts, $api);
        $auth = new AuthService($factory, [], $logger);
        $_SESSION['oauth_state'] = 'fixture';
        $_SESSION['oauth_verifier'] = 'fixture';
        self::assertFalse($auth->handleCallback('synthetic-code', 'fixture'));
    }

    public function testTemporaryFailurePreservesSessionAndSharedHoldPreventsAnotherRefresh(): void
    {
        $before = $_SESSION;
        $accounts = $this->createMock(Request::class);
        $accounts->expects(self::once())->method('account')->willThrowException(new SpotifyWebAPIException('Synthetic outage', 503));
        $accounts->method('getLastResponse')->willReturn(['body' => (object) ['error' => 'temporary'], 'headers' => []]);
        [$auth, $cache, $locks] = $this->fixture($accounts);
        for ($n = 0; $n < 2; $n++) {
            try {
                $auth->api();
                self::fail('Expected temporary failure');
            } catch (SpotifyAuthorizationUnavailableException $e) {
                self::assertGreaterThanOrEqual(59, $e->retryAfter);
            }
            self::assertSame($before, $_SESSION);
        }
        $notCalled = $this->createMock(Request::class);
        $notCalled->expects(self::never())->method('account');
        $other = new AuthService(new ClientFactory('fixture', static fn(): string => 'fixture', 'https://example.test/callback', $cache, $locks, $notCalled), [], new NullLogger());
        $this->expectException(SpotifyAuthorizationUnavailableException::class);
        $other->api();
    }
    public function testLongAccountsWaitKeepsCredentialsAndReturnsControlled429FromAdd(): void
    {
        $before = $_SESSION;
        $accounts = $this->createMock(Request::class);
        $accounts->expects(self::once())->method('account')->willThrowException(new SpotifyWebAPIException('Synthetic wait', 429));
        $accounts->method('getLastResponse')->willReturn(['headers' => ['retry-after' => '90000']]);
        [$auth, $cache] = $this->fixture($accounts);
        $action = new AddAlbumAction($auth, new PlaylistService($auth, $cache, new NullLogger(), 'Play Later'), new NullLogger());
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/playlist/add')->withParsedBody(['album_id' => str_repeat('a', 22)]);
        $response = $action($request, new Response());
        self::assertSame(429, $response->getStatusCode());
        self::assertGreaterThanOrEqual(89999, (int) $response->getHeaderLine('Retry-After'));
        self::assertSame('spotify_wait', json_decode((string) $response->getBody(), true)['error']);
        self::assertSame($before, $_SESSION);
        $this->expectException(SpotifyWaitException::class);
        $auth->api();
    }
    public function testTemporaryRefreshReturns503InsteadOfAskingForLogin(): void
    {
        $before = $_SESSION;
        $accounts = $this->createMock(Request::class);
        $accounts->expects(self::once())->method('account')->willThrowException(new SpotifyWebAPIException('Synthetic transport failure', 0));
        [$auth, $cache] = $this->fixture($accounts);
        $action = new AddAlbumAction($auth, new PlaylistService($auth, $cache, new NullLogger(), 'Play Later'), new NullLogger());
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/playlist/add')->withParsedBody(['album_id' => str_repeat('a', 22)]);
        $response = $action($request, new Response());
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('spotify_temporary', json_decode((string) $response->getBody(), true)['error']);
        self::assertSame($before, $_SESSION);
    }
    public function testOnlyExplicitRejectedRefreshGrantClearsSpotifyAuthentication(): void
    {
        $accounts = $this->createMock(Request::class);
        $accounts->method('account')->willThrowException(new SpotifyWebAPIException('Synthetic revoked', 400));
        $accounts->method('getLastResponse')->willReturn(['body' => (object) ['error' => 'invalid_grant']]);
        [$auth] = $this->fixture($accounts);
        self::assertNull($auth->api());
        self::assertFalse($auth->isLoggedIn());
        self::assertSame(['csrf' => 'preserve'], $_SESSION);
    }
    public function testClientFailureDoesNotDeleteUserGrant(): void
    {
        $before = $_SESSION;
        $accounts = $this->createMock(Request::class);
        $accounts->method('account')->willThrowException(new SpotifyWebAPIException('Synthetic client failure', 400));
        $accounts->method('getLastResponse')->willReturn(['body' => (object) ['error' => 'invalid_client']]);
        [$auth] = $this->fixture($accounts);
        try {
            $auth->api();
            self::fail('Expected unavailable');
        } catch (SpotifyAuthorizationUnavailableException) {
            self::assertSame($before, $_SESSION);
        }
    }
    public function testSuccessPersistsRotatedTokensAndMalformedSuccessRetainsOldGrant(): void
    {
        $accounts = $this->createMock(Request::class);
        $accounts->method('account')->willReturn(['body' => (object) ['access_token' => 'synthetic-new', 'refresh_token' => 'synthetic-rotated', 'expires_in' => 3600]]);
        [$auth] = $this->fixture($accounts);
        self::assertNotNull($auth->api());
        self::assertSame('synthetic-new', $_SESSION['spotify']['access_token']);
        self::assertSame('synthetic-rotated', $_SESSION['spotify']['refresh_token']);
        $_SESSION['spotify']['expires_at'] = 0;
        $before = $_SESSION;
        $malformed = $this->createMock(Request::class);
        $malformed->expects(self::once())->method('account')->willReturn(['body' => (object) ['unexpected' => true]]);
        [$bad] = $this->fixture($malformed);
        try {
            $bad->api();
            self::fail('Expected unavailable');
        } catch (SpotifyAuthorizationUnavailableException) {
            self::assertSame($before, $_SESSION);
        }
    }
}
