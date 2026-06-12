<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use PlayLater\Domain\Album;

final class AlbumTest extends TestCase
{
    public function testFullConstruction(): void
    {
        $releaseDate = new \DateTimeImmutable('2026-06-12', new \DateTimeZone('America/New_York'));

        $album = new Album(
            spotifyId: '4iV5W9uYEdYUVa79Axb7Rh',
            name: 'Test Album',
            albumType: 'album',
            releaseDate: $releaseDate,
            trackCount: 12,
            popularity: 73,
            imageUrl: 'https://i.scdn.co/image/abc123',
            artists: [['id' => '1abc', 'name' => 'Test Artist']],
            genres: ['indie rock', 'shoegaze'],
        );

        self::assertSame('4iV5W9uYEdYUVa79Axb7Rh', $album->spotifyId);
        self::assertSame('Test Album', $album->name);
        self::assertSame('album', $album->albumType);
        self::assertSame($releaseDate, $album->releaseDate);
        self::assertSame(12, $album->trackCount);
        self::assertSame(73, $album->popularity);
        self::assertSame('https://i.scdn.co/image/abc123', $album->imageUrl);
        self::assertSame([['id' => '1abc', 'name' => 'Test Artist']], $album->artists);
        self::assertSame(['indie rock', 'shoegaze'], $album->genres);
    }

    public function testDefaults(): void
    {
        $album = new Album(spotifyId: null, name: 'Sparse Album');

        self::assertNull($album->spotifyId);
        self::assertSame('Sparse Album', $album->name);
        self::assertNull($album->albumType);
        self::assertNull($album->releaseDate);
        self::assertNull($album->trackCount);
        self::assertNull($album->popularity);
        self::assertNull($album->imageUrl);
        self::assertSame([], $album->artists);
        self::assertSame([], $album->genres);
    }

    public function testIsReadonly(): void
    {
        $album = new Album(spotifyId: null, name: 'Immutable');

        $this->expectException(\Error::class);

        /** @phpstan-ignore-next-line intentional readonly violation */
        $album->name = 'Mutated';
    }
}
