<?php

declare(strict_types=1);

namespace PlayLater\Domain;

/**
 * Immutable album DTO hydrated from the `albums` table.
 */
final readonly class Album
{
    /**
     * @param list<array{id: ?string, name: string}> $artists
     * @param list<string>                           $genres
     */
    public function __construct(
        public ?string $spotifyId,
        public string $name,
        public ?string $albumType = null,
        public ?\DateTimeImmutable $releaseDate = null,
        public ?int $trackCount = null,
        public ?int $popularity = null,
        public ?string $imageUrl = null,
        public array $artists = [],
        public array $genres = [],
        public ?string $groupMbid = null,
    ) {}
}
