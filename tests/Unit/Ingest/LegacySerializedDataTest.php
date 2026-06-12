<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Ingest;

use PHPUnit\Framework\TestCase;
use PlayLater\Ingest\LegacySerializedData;

final class LegacySerializedDataTest extends TestCase
{
    /**
     * @param array<string, string> $properties
     */
    private function artistObject(array $properties): \stdClass
    {
        $artist = new \stdClass();
        foreach ($properties as $key => $value) {
            $artist->{$key} = $value;
        }

        return $artist;
    }

    private function twoArtistBlob(): string
    {
        // Long uri padding pushes the second artist's name past byte 1024,
        // reproducing the legacy VARCHAR truncation failure mode.
        $first = $this->artistObject([
            'id' => '1111111111111111111111',
            'name' => 'First Artist',
            'uri' => 'spotify:artist:1111111111111111111111' . str_repeat('x', 776),
        ]);
        $second = $this->artistObject([
            'id' => '2222222222222222222222',
            'name' => 'Second Artist With A Considerably Longer Name',
            'uri' => 'spotify:artist:2222222222222222222222',
        ]);

        return serialize([$first, $second]);
    }

    public function testCleanBlobUnserializesCompletely(): void
    {
        $blob = $this->twoArtistBlob();

        $result = LegacySerializedData::artists($blob);

        self::assertTrue($result['complete']);
        self::assertSame([
            ['id' => '1111111111111111111111', 'name' => 'First Artist'],
            ['id' => '2222222222222222222222', 'name' => 'Second Artist With A Considerably Longer Name'],
        ], $result['artists']);
    }

    public function testTruncatedBlobSalvagesIntactArtists(): void
    {
        $blob = $this->twoArtistBlob();
        self::assertGreaterThan(1024, \strlen($blob), 'fixture must exceed the legacy varchar limit');

        // Truncation must land inside the second artist's record (after its
        // name marker begins) for the fixture to model the real failure.
        $secondNamePos = strpos($blob, 's:4:"name";', (int) strpos($blob, '2222222222222222222222'));
        self::assertIsInt($secondNamePos);
        self::assertGreaterThan($secondNamePos, 1024, 'truncation point must cut the second artist');

        $truncated = substr($blob, 0, 1024);

        $result = LegacySerializedData::artists($truncated);

        self::assertFalse($result['complete']);
        self::assertSame([
            ['id' => '1111111111111111111111', 'name' => 'First Artist'],
        ], $result['artists']);
    }

    public function testIntactBytesSalvageBothArtistsWhenWrapperIsBroken(): void
    {
        // Chop only the final closing brace: unserialize() fails but every
        // id/name pair is byte-intact, so the scanner recovers both.
        $blob = substr($this->twoArtistBlob(), 0, -1);

        $result = LegacySerializedData::artists($blob);

        self::assertFalse($result['complete']);
        self::assertCount(2, $result['artists']);
        self::assertSame('First Artist', $result['artists'][0]['name']);
        self::assertSame('Second Artist With A Considerably Longer Name', $result['artists'][1]['name']);
    }

    public function testSalvageReadsByteExactNamesWithQuotesAndMultibyte(): void
    {
        $tricky = $this->artistObject([
            'id' => '3333333333333333333333',
            'name' => 'Beyoncé "Queen B" Knowles',
            'uri' => 'spotify:artist:3333333333333333333333',
        ]);
        $plain = $this->artistObject([
            'id' => '4444444444444444444444',
            'name' => 'Plain Artist',
            'uri' => 'spotify:artist:4444444444444444444444',
        ]);

        // Break the wrapper so the salvage path runs.
        $blob = substr(serialize([$tricky, $plain]), 0, -1);

        $result = LegacySerializedData::artists($blob);

        self::assertFalse($result['complete']);
        self::assertSame([
            ['id' => '3333333333333333333333', 'name' => 'Beyoncé "Queen B" Knowles'],
            ['id' => '4444444444444444444444', 'name' => 'Plain Artist'],
        ], $result['artists']);
    }

    public function testGarbageYieldsNothing(): void
    {
        self::assertSame(['artists' => [], 'complete' => false], LegacySerializedData::artists('total garbage'));
        self::assertSame(['artists' => [], 'complete' => false], LegacySerializedData::artists(null));
        self::assertSame(['artists' => [], 'complete' => false], LegacySerializedData::artists(''));
        self::assertSame([], LegacySerializedData::genres('total garbage'));
        self::assertSame([], LegacySerializedData::genres(null));
    }

    public function testGenresCleanAndSalvaged(): void
    {
        $genres = ['indie rock', 'shoegaze', 'dream pop'];
        $blob = serialize($genres);

        self::assertSame($genres, LegacySerializedData::genres($blob));

        // Truncated mid-final-value: salvage the intact leading strings.
        $truncated = substr($blob, 0, \strlen($blob) - 6);
        self::assertSame(['indie rock', 'shoegaze'], LegacySerializedData::genres($truncated));
    }
}
