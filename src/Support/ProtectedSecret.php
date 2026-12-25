<?php

declare(strict_types=1);

namespace PlayLater\Support;

final class ProtectedSecret
{
    private const ERROR = 'Secret configuration unavailable.';

    public static function read(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? '';
        $path = $_ENV[$name . '_FILE'] ?? $_SERVER[$name . '_FILE'] ?? '';

        if ($path !== '') {
            // Never silently fall back to a stale credential during rotation.
            if ($value !== '' || !str_starts_with($path, '/') || str_contains($path, "\0")) {
                throw new \RuntimeException(self::ERROR);
            }

            $file = @realpath($path);
            if ($file === false || str_starts_with($file, dirname(__DIR__, 2) . '/') || !@is_file($file)) {
                throw new \RuntimeException(self::ERROR);
            }

            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw new \RuntimeException(self::ERROR);
            }

            try {
                $mode = fstat($handle)['mode'] ?? 0;
                // Validate the opened file, including its type and read permissions.
                if (($mode & 0170000) !== 0100000 || !in_array($mode & 0777, [0400, 0440, 0600, 0640], true)) {
                    throw new \RuntimeException(self::ERROR);
                }
                $contents = @stream_get_contents($handle, 4099);
            } finally {
                fclose($handle);
            }
            if ($contents === false) {
                throw new \RuntimeException(self::ERROR);
            }
            $value = preg_replace('/\r?\n\z/', '', $contents);
        }

        if (!is_string($value) || !preg_match('/\A[^\r\n\x00]{1,4096}\z/', $value)) {
            throw new \RuntimeException(self::ERROR);
        }

        return $value;
    }
}
