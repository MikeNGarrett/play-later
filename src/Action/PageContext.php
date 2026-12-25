<?php

declare(strict_types=1);

namespace PlayLater\Action;

use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\PlaylistService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;

/**
 * Shared helpers for page actions: the universal template context
 * (logged_in / user / csrf), offset parsing, pagination URL building
 * (mirrors legacy home.php:518-541), and release-week/archive helpers.
 */
trait PageContext
{
    private const MAX_OFFSET = 25000;

    /**
     * @return array{logged_in: bool, user: ?array{id: string, display_name: string}, csrf: array{name: ?string, value: ?string}}
     */
    private function buildContext(ServerRequestInterface $request, AuthService $auth, Guard $guard): array
    {
        $user = $auth->isLoggedIn() ? $auth->user() : null;

        $name = $request->getAttribute($guard->getTokenNameKey());
        $value = $request->getAttribute($guard->getTokenValueKey());

        return [
            'logged_in' => $user !== null,
            'user' => $user,
            'csrf' => [
                'name' => \is_string($name) ? $name : null,
                'value' => \is_string($value) ? $value : null,
            ],
        ];
    }

    /**
     * Legacy bounds: numeric, 0 <= offset < 25000, default 0.
     *
     * @param array<string, mixed> $queryParams
     */
    private function parseOffset(array $queryParams): int
    {
        $raw = $queryParams['offset'] ?? null;

        if (!\is_string($raw) && !\is_int($raw)) {
            return 0;
        }

        if (!is_numeric($raw)) {
            return 0;
        }

        $offset = (int) $raw;

        if ($offset < 0 || $offset >= self::MAX_OFFSET) {
            return 0;
        }

        return $offset;
    }

    /**
     * Prev hidden at offset 0; "back to start" when 0 < offset < limit.
     *
     * @param array<string, mixed> $queryParams
     *
     * @return array{page: int, prev_url: ?string, next_url: ?string, limit: int}
     */
    private function buildPagination(array $queryParams, int $offset, int $limit, bool $hasNext): array
    {
        $prev = null;

        if ($offset - $limit >= 0) {
            $prev = $this->offsetUrl($queryParams, $offset - $limit);
        } elseif ($offset !== 0) {
            $prev = $this->offsetUrl($queryParams, 0);
        }

        return [
            'page' => intdiv($offset, $limit) + 1,
            'prev_url' => $prev,
            'next_url' => $hasNext ? $this->offsetUrl($queryParams, $offset + $limit) : null,
            'limit' => $limit,
        ];
    }

    /**
     * Preserve all query args except offset and q (legacy home.php semantics).
     *
     * @param array<string, mixed> $queryParams
     */
    private function offsetUrl(array $queryParams, int $offset): string
    {
        unset($queryParams['offset'], $queryParams['q']);

        return '?' . http_build_query(['offset' => $offset] + $queryParams);
    }

    /**
     * Request one extra row, then trim it off when present so pagination can
     * reflect whether another page is actually available.
     *
     * @template T
     *
     * @param list<T> $items
     *
     * @return array{items: list<T>, has_next: bool}
     */
    private function pageSlice(array $items, int $limit): array
    {
        if (count($items) <= $limit) {
            return ['items' => $items, 'has_next' => false];
        }

        /** @var list<T> $page */
        $page = array_slice($items, 0, $limit);

        return ['items' => $page, 'has_next' => true];
    }

    /**
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return list<array{url: string, label: string}>
     */
    private function releaseWeeks(array $weeks): array
    {
        $links = [];

        foreach ($weeks as $friday) {
            $links[] = [
                'url' => sprintf(
                    '/date/%s/%s/%s/',
                    $friday->format('d'),
                    $friday->format('m'),
                    $friday->format('Y'),
                ),
                'label' => $friday->format('F j, Y'),
            ];
        }

        return $links;
    }

    /**
     * The page must render even when Spotify is down (legacy died here).
     *
     * @return array<string, true>
     */
    private function inPlaylistSet(AuthService $auth, PlaylistService $playlists, LoggerInterface $logger): array
    {
        if (!$auth->isLoggedIn()) {
            return [];
        }

        $user = $auth->user();

        if ($user === null) {
            return [];
        }

        try {
            return $playlists->albumIdSet($user['id']);
        } catch (\Throwable $e) {
            $logger->warning('Could not load playlist album set; rendering page without it.', [
                'exception' => $e::class,
                'user_id' => $user['id'],
            ]);

            return [];
        }
    }

    /**
     * Date-only "today" in the site's canonical timezone.
     */
    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('America/New_York'));
    }
}
