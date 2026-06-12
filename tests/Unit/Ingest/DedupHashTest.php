<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Ingest;

use PHPUnit\Framework\TestCase;
use PlayLater\Ingest\ReleaseIngestor;

final class DedupHashTest extends TestCase
{
    public function testHashIsBinarySha1(): void
    {
        self::assertSame(20, \strlen(ReleaseIngestor::dedupHash('Artist', 'Album')));
    }

    public function testDeluxeEditionParentheticalIsStripped(): void
    {
        self::assertSame(
            ReleaseIngestor::dedupHash('Artist', 'Album'),
            ReleaseIngestor::dedupHash('Artist', 'Album (Deluxe Edition)'),
        );
    }

    public function testOtherKnownParentheticalsAreStripped(): void
    {
        $base = ReleaseIngestor::dedupHash('Artist', 'Album');

        self::assertSame($base, ReleaseIngestor::dedupHash('Artist', 'Album (Expanded)'));
        self::assertSame($base, ReleaseIngestor::dedupHash('Artist', 'Album (Remastered 2026)'));
        self::assertSame($base, ReleaseIngestor::dedupHash('Artist', 'Album (Bonus Track Version)'));
        self::assertSame($base, ReleaseIngestor::dedupHash('Artist', 'Album (Anniversary Edition)'));
    }

    public function testUnrelatedParentheticalIsKept(): void
    {
        self::assertNotSame(
            ReleaseIngestor::dedupHash('Artist', 'Album'),
            ReleaseIngestor::dedupHash('Artist', 'Album (Live)'),
        );
    }

    public function testDiacriticsFold(): void
    {
        self::assertSame(
            ReleaseIngestor::dedupHash('Beyonce', 'Cafe Bleu'),
            ReleaseIngestor::dedupHash('Beyoncé', 'Café Bleu'),
        );
    }

    public function testCaseFolds(): void
    {
        self::assertSame(
            ReleaseIngestor::dedupHash('the national', 'sleep well beast'),
            ReleaseIngestor::dedupHash('The National', 'SLEEP WELL BEAST'),
        );
    }

    public function testPunctuationAndWhitespaceCollapse(): void
    {
        self::assertSame(
            ReleaseIngestor::dedupHash('ACDC', 'Back In Black'),
            ReleaseIngestor::dedupHash('AC/DC', 'Back   in - Black!'),
        );
    }

    public function testDifferentAlbumsDiffer(): void
    {
        self::assertNotSame(
            ReleaseIngestor::dedupHash('Artist', 'Album One'),
            ReleaseIngestor::dedupHash('Artist', 'Album Two'),
        );
    }
}
