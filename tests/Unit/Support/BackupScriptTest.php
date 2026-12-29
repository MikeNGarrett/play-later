<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class BackupScriptTest extends TestCase
{
    public function testFailedDumpsCannotReplaceOrPruneGoodBackups(): void
    {
        if (!is_executable('/bin/sh')) {
            self::markTestSkipped('The backup script requires a POSIX shell.');
        }

        $process = proc_open(
            ['/bin/sh', __DIR__ . '/../../backup.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            ['PATH' => '/usr/bin:/bin', 'TMPDIR' => sys_get_temp_dir()],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), (string) $output);
        self::assertStringContainsString('Backup failure, publication and retention checks passed.', (string) $output);
    }
}
