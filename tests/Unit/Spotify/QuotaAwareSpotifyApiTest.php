<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Spotify;

use PHPUnit\Framework\TestCase;
use PlayLater\Spotify\QuotaAwareSpotifyApi;
use PlayLater\Spotify\SpotifyWaitException;
use SpotifyWebAPI\Request;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class QuotaAwareSpotifyApiTest extends TestCase
{
    public function testLongProviderWaitIsSharedWithoutAnotherRequestOrRetry(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $locks = new LockFactory(new FlockStore(sys_get_temp_dir()));
        $api = new QuotaAwareSpotifyApi($cache, $locks);
        $options = new \ReflectionProperty(SpotifyWebAPI::class, 'options');
        self::assertFalse($options->getValue($api)['auto_retry']);

        $request = $this->createMock(Request::class);
        $request->expects(self::once())->method('api')
            ->willThrowException(new SpotifyWebAPIException('Synthetic wait', 429));
        $request->method('getLastResponse')->willReturn(['headers' => ['retry-after' => '90000']]);
        (new \ReflectionProperty(SpotifyWebAPI::class, 'request'))->setValue($api, $request);

        try {
            $api->getAlbum(str_repeat('a', 22));
            self::fail('Expected a provider wait');
        } catch (SpotifyWaitException $error) {
            self::assertGreaterThanOrEqual(89999, $error->retryAfter);
        }
        $other = new QuotaAwareSpotifyApi($cache, $locks);
        $notCalled = $this->createMock(Request::class);
        $notCalled->expects(self::never())->method('api');
        (new \ReflectionProperty(SpotifyWebAPI::class, 'request'))->setValue($other, $notCalled);
        $this->expectException(SpotifyWaitException::class);
        $other->getAlbum(str_repeat('b', 22));
    }

    public function testNonRateErrorsDoNotCreateAProviderHold(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $api = new QuotaAwareSpotifyApi($cache, new LockFactory(new FlockStore(sys_get_temp_dir())));
        $request = $this->createMock(Request::class);
        $request->method('api')->willThrowException(new SpotifyWebAPIException('Synthetic failure', 503));
        (new \ReflectionProperty(SpotifyWebAPI::class, 'request'))->setValue($api, $request);
        try {
            $api->getAlbum(str_repeat('a', 22));
        } catch (SpotifyWebAPIException $error) {
            self::assertSame(503, $error->getCode());
        }
        self::assertFalse($cache->has('spotify.provider_wait'));
    }
}
