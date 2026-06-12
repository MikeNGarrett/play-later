<?php

declare(strict_types=1);

namespace PlayLater\Ingest;

final readonly class DiscoveredRelease
{
    /**
     * @param list<array{id: ?string, name: string}> $artists max 5, ordered
     */
    public function __construct(
        public ?string $spotifyId,
        public ?string $releaseMbid,
        public string $name,
        public array $artists,
        public ?\DateTimeImmutable $releaseDate,
        public string $releaseDatePrecision, // 'day'|'month'|'year'
        public ?string $albumType,           // 'album'|'single'|'compilation'|null
        public ?int $trackCount,
        public ?string $imageUrl,
        public string $imageSource,          // 'spotify'|'caa'
        public string $provider,
    ) {}
}
