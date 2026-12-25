<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Spotify;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\ClientFactory;
use PlayLater\Spotify\ClientSecret;
use PlayLater\Spotify\SpotifyAuthorizationUnavailableException;

#[BackupGlobals(true)]
final class ClientSecretTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        foreach (['SPOTIFY_CLIENT_SECRET', 'SPOTIFY_CLIENT_SECRET_FILE'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->file = tempnam(sys_get_temp_dir(), 'pl-test-');
        chmod($this->file, 0600);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testEnvironmentAndRotatedFileReachTheSdkWithoutEnteringSharedSettings(): void
    {
        $_ENV['SPOTIFY_CLIENT_ID'] = 'fixture';
        $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] = '';
        $_ENV['SPOTIFY_CLIENT_SECRET'] = 'synthetic-env';
        $root = dirname(__DIR__, 3);
        $settings = require $root . '/config/settings.php';
        self::assertArrayNotHasKey('client_secret', $settings['spotify']);
        $container = (require $root . '/config/container.php')($settings);
        $factory = $container->get(ClientFactory::class);
        self::assertSame('synthetic-env', $factory->makeSession()->getClientSecret());

        $_ENV['SPOTIFY_CLIENT_SECRET'] = '';
        $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] = $this->file;
        file_put_contents($this->file, "synthetic-one\r\n");
        self::assertSame('synthetic-one', $factory->makeSession()->getClientSecret());
        file_put_contents($this->file, "synthetic-two\n");
        self::assertSame('synthetic-two', $factory->makeSession()->getClientSecret());
    }

    public function testBadConfigurationNeverLeaksValuesOrFallsBack(): void
    {
        $marker = 'fixture-not-for-output';
        file_put_contents($this->file, $marker);
        foreach ([
            ['', ''],
            [$marker, $this->file],
            ['', 'relative-path'],
            ['', $this->file . '.missing'],
            ['', __FILE__],
            ['', 'php://memory'],
            ["$marker\nsecond", ''],
        ] as [$direct, $file]) {
            $_ENV['SPOTIFY_CLIENT_SECRET'] = $direct;
            $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] = $file;
            $this->assertUnavailable($marker);
        }

        $_ENV['SPOTIFY_CLIENT_SECRET'] = '';
        $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] = $this->file;
        foreach (['', "$marker\nsecond", str_repeat('a', 4097), " $marker", "$marker\0"] as $value) {
            file_put_contents($this->file, $value);
            $this->assertUnavailable($marker);
        }
        file_put_contents($this->file, $marker);
        chmod($this->file, 0644);
        clearstatcache();
        $this->assertUnavailable($marker);
    }

    public function testMissingSecretPreservesAnExistingGrantWithoutSendingARefresh(): void
    {
        $_ENV['SPOTIFY_CLIENT_ID'] = 'fixture';
        $_ENV['SPOTIFY_CLIENT_SECRET'] = $_ENV['SPOTIFY_CLIENT_SECRET_FILE'] = '';
        $root = dirname(__DIR__, 3);
        $settings = require $root . '/config/settings.php';
        $container = (require $root . '/config/container.php')($settings);
        $auth = $container->get(AuthService::class);
        self::assertNull($auth->api());
        $before = $_SESSION = [
            'spotify' => ['access_token' => 'expired', 'refresh_token' => 'synthetic-refresh', 'expires_at' => 0],
            'user' => ['id' => 'fixture'],
        ];
        try {
            $auth->api();
            self::fail('Expected configuration error');
        } catch (SpotifyAuthorizationUnavailableException $e) {
            self::assertSame(503, $e->getCode());
            self::assertSame($before, $_SESSION);
        }
    }

    private function assertUnavailable(string $marker): void
    {
        try {
            ClientSecret::read();
            self::fail('Expected configuration error');
        } catch (SpotifyAuthorizationUnavailableException $e) {
            self::assertStringNotContainsString($marker, $e->getMessage());
            self::assertStringNotContainsString($this->file, $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }
}
