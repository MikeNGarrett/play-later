<?php

declare(strict_types=1);

namespace PlayLater\Ingest;

use PlayLater\Spotify\SpotifyClient;
use Psr\Log\LoggerInterface;

/**
 * Discovers releases by paging the Spotify search endpoint for `tag:new`
 * (everything released in the last two weeks), like the legacy cron did —
 * but with a hard page cap and a bounded date scan instead of crawling
 * the entire result set every run.
 */
final class SpotifyTagNewProvider implements NewReleaseProviderInterface
{
    public const NAME = 'spotify_tag_new';

    private const PAGE_SIZE = 50;
    private const MAX_PAGES = 200;
    private const LOOKBACK_DAYS = 14;

    // Spotify search rejects limit + offset > 1000 (HTTP 400), so the deepest
    // reachable page starts at offset 1000 - PAGE_SIZE.
    private const MAX_OFFSET = 1000 - self::PAGE_SIZE;

    public function __construct(
        private readonly SpotifyClient $client,
        private readonly LoggerInterface $logger,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function isAvailable(): bool
    {
        try {
            $this->client->searchTagNew(1, 0);

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Spotify tag:new probe failed.', ['exception' => $e::class, 'code' => $e->getCode()]);

            return false;
        }
    }

    /**
     * @return iterable<DiscoveredRelease>
     */
    public function fetchNewReleases(\DateTimeImmutable $since): iterable
    {
        $cutoff = $since->modify(sprintf('-%d days', self::LOOKBACK_DAYS));
        $totalPages = 1;

        for ($pageNo = 0; $pageNo <= $totalPages && $pageNo < self::MAX_PAGES; $pageNo++) {
            $offset = $pageNo * self::PAGE_SIZE;
            if ($offset > self::MAX_OFFSET) {
                return;
            }

            try {
                $result = $this->client->searchTagNew(self::PAGE_SIZE, $offset);
            } catch (\Throwable $e) {
                $this->logger->warning('tag:new search page failed; stopping scan.', [
                    'page' => $pageNo,
                    'exception' => $e::class,
                ]);

                return;
            }

            $albums = $result->albums ?? null;
            if (!\is_object($albums)) {
                return;
            }

            // Recompute total pages each page, like the legacy cron, hard-capped.
            $limit = max(1, (int) ($albums->limit ?? self::PAGE_SIZE));
            $totalPages = min((int) floor((int) ($albums->total ?? 0) / $limit), self::MAX_PAGES);

            $items = \is_array($albums->items ?? null) ? $albums->items : [];
            if ($items === []) {
                return;
            }

            $mapped = 0;
            $olderThanCutoff = 0;

            foreach ($items as $item) {
                $release = $this->map($item);
                if ($release === null) {
                    continue;
                }

                $mapped++;
                if ($release->releaseDate !== null && $release->releaseDate < $cutoff) {
                    $olderThanCutoff++;
                }

                yield $release;
            }

            // Bounded scan: once a full page is entirely older than the window
            // we care about, everything deeper is stale too.
            if (\count($items) >= self::PAGE_SIZE && $mapped > 0 && $olderThanCutoff === $mapped) {
                return;
            }
        }
    }

    private function map(object $item): ?DiscoveredRelease
    {
        $spotifyId = isset($item->id) && \is_string($item->id) && $item->id !== '' ? $item->id : null;
        $name = isset($item->name) && \is_string($item->name) ? trim($item->name) : '';

        if ($spotifyId === null || $name === '') {
            return null;
        }

        $artists = [];
        foreach (\array_slice(\is_array($item->artists ?? null) ? $item->artists : [], 0, 5) as $artist) {
            if (!\is_object($artist) || !isset($artist->name) || !\is_string($artist->name)) {
                continue;
            }
            $artists[] = [
                'id' => isset($artist->id) && \is_string($artist->id) ? $artist->id : null,
                'name' => $artist->name,
            ];
        }

        $precision = isset($item->release_date_precision) && \is_string($item->release_date_precision)
            ? $item->release_date_precision
            : 'day';
        if (!\in_array($precision, ['day', 'month', 'year'], true)) {
            $precision = 'day';
        }

        $albumType = isset($item->album_type) && \is_string($item->album_type) ? $item->album_type : null;
        if (!\in_array($albumType, ['album', 'single', 'compilation'], true)) {
            $albumType = null;
        }

        $imageUrl = null;
        if (isset($item->images[0]->url) && \is_string($item->images[0]->url)) {
            $imageUrl = $item->images[0]->url;
        }

        $trackCount = isset($item->total_tracks) && is_numeric($item->total_tracks)
            ? (int) $item->total_tracks
            : null;

        return new DiscoveredRelease(
            spotifyId: $spotifyId,
            releaseMbid: null,
            name: $name,
            artists: $artists,
            releaseDate: $this->parseReleaseDate($item->release_date ?? null, $precision),
            releaseDatePrecision: $precision,
            albumType: $albumType,
            trackCount: $trackCount,
            imageUrl: $imageUrl,
            imageSource: 'spotify',
            provider: self::NAME,
        );
    }

    private function parseReleaseDate(mixed $raw, string $precision): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || $raw === '') {
            return null;
        }

        $normalized = match ($precision) {
            'year' => $raw . '-01-01',
            'month' => $raw . '-01',
            default => $raw,
        };

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $normalized,
            new \DateTimeZone('America/New_York'),
        );

        return $date === false ? null : $date;
    }
}
