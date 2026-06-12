<?php

declare(strict_types=1);

namespace PlayLater\Support;

/**
 * Tolerant JSON helpers for hydrating database columns.
 */
final class Json
{
    private function __construct() {}

    /**
     * Decode a JSON string that is expected to contain a list.
     *
     * Malformed JSON, non-array payloads, and null input all yield an
     * empty array rather than throwing.
     *
     * @return list<mixed>
     */
    public static function decodeList(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        return array_values($decoded);
    }
}
