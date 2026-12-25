<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use PlayLater\Support\ProtectedSecret;

#[BackupGlobals(true)]
final class ProtectedSecretTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $_ENV['DB_PASS'] = '';
        $_ENV['DB_PASS_FILE'] = '';
        $this->file = tempnam(sys_get_temp_dir(), 'pl-test-');
        chmod($this->file, 0640);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testFileAndDevelopmentSourcesStayOutOfSharedSettings(): void
    {
        $root = dirname(__DIR__, 3);
        $_ENV['DB_PASS'] = 'fixture';
        self::assertSame('fixture', ProtectedSecret::read('DB_PASS'));
        $_ENV['DB_PASS'] = '';
        $_ENV['DB_PASS_FILE'] = $this->file;
        $value = ' test #$"\\ ';
        file_put_contents($this->file, $value . "\r\n");
        $settings = require $root . '/config/settings.php';
        self::assertArrayNotHasKey('pass', $settings['db']);
        $phinx = require $root . '/phinx.php';
        self::assertSame($value, $phinx['environments']['app']['pass']);
        file_put_contents($this->file, "replacement\n");
        self::assertSame('replacement', ProtectedSecret::read('DB_PASS'));
    }

    public function testUnsafeFilesAndConflictsFailWithoutRevealingTheValue(): void
    {
        $_ENV['DB_PASS_FILE'] = $this->file;
        foreach ([
            ['', "one\ntwo", 0600],
            ['', "one\0two", 0600],
            ['', '', 0600],
            ['', str_repeat('x', 4097), 0600],
            ['', 'fixture', 0644],
            ['other', 'fixture', 0640],
        ] as [$direct, $contents, $mode]) {
            $_ENV['DB_PASS'] = $direct;
            file_put_contents($this->file, $contents);
            chmod($this->file, $mode);
            try {
                ProtectedSecret::read('DB_PASS');
                self::fail('Invalid configuration accepted');
            } catch (\RuntimeException $e) {
                self::assertSame('Secret configuration unavailable.', $e->getMessage());
            }
        }
    }
}
