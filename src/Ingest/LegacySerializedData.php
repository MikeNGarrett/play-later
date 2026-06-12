<?php

declare(strict_types=1);

namespace PlayLater\Ingest;

/**
 * Parsers for the legacy database's PHP-serialized artists/genres blobs.
 *
 * The legacy columns were VARCHARs, so many blobs are truncated mid-stream
 * and fail unserialize(). The salvage scanner walks the raw bytes looking for
 * s:2:"id";s:N:"..." / s:4:"name";s:N:"..." sequences, reading EXACTLY N
 * bytes per value — serialize() lengths are byte counts, and names contain
 * quotes and multibyte UTF-8, so naive regexes over [^"]+ corrupt data.
 */
final class LegacySerializedData
{
    private const MAX_ARTISTS = 5;

    /**
     * @return array{artists: list<array{id: ?string, name: string}>, complete: bool}
     */
    public static function artists(?string $blob): array
    {
        if ($blob === null || trim($blob) === '') {
            return ['artists' => [], 'complete' => false];
        }

        $data = @unserialize($blob, ['allowed_classes' => ['stdClass']]);
        if (\is_array($data)) {
            $artists = [];
            foreach ($data as $artist) {
                if (!$artist instanceof \stdClass || !isset($artist->name) || !\is_string($artist->name)) {
                    continue;
                }
                $artists[] = [
                    'id' => isset($artist->id) && \is_string($artist->id) ? $artist->id : null,
                    'name' => $artist->name,
                ];
            }

            return ['artists' => \array_slice($artists, 0, self::MAX_ARTISTS), 'complete' => true];
        }

        return ['artists' => \array_slice(self::salvageArtists($blob), 0, self::MAX_ARTISTS), 'complete' => false];
    }

    /**
     * @return list<string>
     */
    public static function genres(?string $blob): array
    {
        if ($blob === null || trim($blob) === '') {
            return [];
        }

        $data = @unserialize($blob, ['allowed_classes' => false]);
        if (\is_array($data)) {
            $genres = [];
            foreach ($data as $genre) {
                if (\is_string($genre) && $genre !== '') {
                    $genres[] = $genre;
                }
            }

            return $genres;
        }

        return self::salvageStrings($blob);
    }

    /**
     * Length-aware scan for id/name pairs, in stream order. An id directly
     * preceding a name belongs to it; a name without a preceding id gets null.
     *
     * @return list<array{id: ?string, name: string}>
     */
    private static function salvageArtists(string $blob): array
    {
        $artists = [];
        $pendingId = null;
        $offset = 0;

        while (true) {
            $posId = strpos($blob, 's:2:"id";', $offset);
            $posName = strpos($blob, 's:4:"name";', $offset);

            if ($posId === false && $posName === false) {
                break;
            }

            if ($posName === false || ($posId !== false && $posId < $posName)) {
                $key = 'id';
                $pos = $posId;
                $skip = \strlen('s:2:"id";');
            } else {
                $key = 'name';
                $pos = $posName;
                $skip = \strlen('s:4:"name";');
            }

            $cursor = $pos + $skip;
            $value = self::readSerializedString($blob, $cursor);

            if ($value === null) {
                // Malformed or truncated value; skip past the marker and keep scanning.
                $offset = $pos + $skip;
                continue;
            }

            if ($key === 'id') {
                $pendingId = $value;
            } else {
                $artists[] = ['id' => $pendingId, 'name' => $value];
                $pendingId = null;
            }

            $offset = $cursor;
        }

        return $artists;
    }

    /**
     * @return list<string>
     */
    private static function salvageStrings(string $blob): array
    {
        $strings = [];
        $offset = 0;

        while (($pos = strpos($blob, 's:', $offset)) !== false) {
            $cursor = $pos;
            $value = self::readSerializedString($blob, $cursor);

            if ($value === null) {
                $offset = $pos + 2;
                continue;
            }

            if ($value !== '') {
                $strings[] = $value;
            }
            $offset = $cursor;
        }

        return $strings;
    }

    /**
     * Reads s:N:"<exactly N bytes>"; at $cursor. Returns null (cursor untouched)
     * when the segment is malformed or the blob is truncated mid-value.
     */
    private static function readSerializedString(string $blob, int &$cursor): ?string
    {
        if (preg_match('/\Gs:(\d+):"/', $blob, $matches, 0, $cursor) !== 1) {
            return null;
        }

        $length = (int) $matches[1];
        $start = $cursor + \strlen($matches[0]);

        // Need the full value plus the closing '";'.
        if ($start + $length + 2 > \strlen($blob)) {
            return null;
        }

        if (substr($blob, $start + $length, 2) !== '";') {
            return null;
        }

        $value = substr($blob, $start, $length);
        $cursor = $start + $length + 2;

        return $value;
    }
}
