<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PlayLater\Domain\FridayWindow;

final class FridayWindowTest extends TestCase
{
    private static function nyDate(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('America/New_York'));
    }

    public function testFridayOnOrBeforeOnAFridayReturnsTheSameDay(): void
    {
        // 2026-06-12 is a Friday. The legacy app subtracted a day first,
        // which rendered the homepage empty every Friday.
        $friday = self::nyDate('2026-06-12');
        $result = FridayWindow::fridayOnOrBefore($friday);

        self::assertSame('2026-06-12', $result->format('Y-m-d'));
        self::assertSame('5', $result->format('N'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function weekdayProvider(): iterable
    {
        yield 'Friday' => ['2026-06-12', '2026-06-12'];
        yield 'Saturday' => ['2026-06-13', '2026-06-12'];
        yield 'Sunday' => ['2026-06-14', '2026-06-12'];
        yield 'Monday' => ['2026-06-15', '2026-06-12'];
        yield 'Tuesday' => ['2026-06-16', '2026-06-12'];
        yield 'Wednesday' => ['2026-06-17', '2026-06-12'];
        yield 'Thursday' => ['2026-06-18', '2026-06-12'];
    }

    #[DataProvider('weekdayProvider')]
    public function testFridayOnOrBeforeForEveryWeekday(string $input, string $expected): void
    {
        $result = FridayWindow::fridayOnOrBefore(self::nyDate($input));

        self::assertSame($expected, $result->format('Y-m-d'));
    }

    public function testFridayOnOrBeforeCrossesYearBoundary(): void
    {
        // 2026-01-01 is a Thursday; the prior Friday is 2025-12-26.
        $result = FridayWindow::fridayOnOrBefore(self::nyDate('2026-01-01'));

        self::assertSame('2025-12-26', $result->format('Y-m-d'));
    }

    public function testFridayOnOrBeforeAcrossSpringForwardDst(): void
    {
        // US DST begins 2026-03-08 (a Sunday).
        $result = FridayWindow::fridayOnOrBefore(self::nyDate('2026-03-08'));

        self::assertSame('2026-03-06', $result->format('Y-m-d'));
        self::assertSame('00:00:00', $result->format('H:i:s'));
    }

    public function testFridayOnOrBeforeAcrossFallBackDst(): void
    {
        // US DST ends 2026-11-01 (a Sunday).
        $result = FridayWindow::fridayOnOrBefore(self::nyDate('2026-11-01'));

        self::assertSame('2026-10-30', $result->format('Y-m-d'));
        self::assertSame('00:00:00', $result->format('H:i:s'));
    }

    public function testFridayOnOrBeforeNormalizesToNewYorkDate(): void
    {
        // Friday 2026-06-12 23:30 UTC is already Friday evening in New York.
        $utc = new \DateTimeImmutable('2026-06-12 23:30:00', new \DateTimeZone('UTC'));
        $result = FridayWindow::fridayOnOrBefore($utc);

        self::assertSame('2026-06-12', $result->format('Y-m-d'));
        self::assertSame('America/New_York', $result->getTimezone()->getName());
        self::assertSame('00:00:00', $result->format('H:i:s'));
    }

    public function testWeekOfReturnsFridayThroughFridayPlusSix(): void
    {
        $week = FridayWindow::weekOf(self::nyDate('2026-06-16')); // a Tuesday

        self::assertSame('2026-06-12', $week['from']->format('Y-m-d'));
        self::assertSame('2026-06-18', $week['to']->format('Y-m-d'));
        self::assertSame('5', $week['from']->format('N'));
    }

    public function testWindowForFilterThisWeek(): void
    {
        $today = self::nyDate('2026-06-16'); // Tuesday

        foreach (['this-week', null, 'anything-else'] as $filter) {
            $window = FridayWindow::windowForFilter($filter, $today);

            self::assertSame('2026-06-12', $window['from']->format('Y-m-d'), var_export($filter, true));
            self::assertSame('2026-06-16', $window['to']->format('Y-m-d'), var_export($filter, true));
        }
    }

    public function testWindowForFilterThisWeekOnAFridayIsNotEmpty(): void
    {
        $window = FridayWindow::windowForFilter('this-week', self::nyDate('2026-06-12'));

        self::assertSame('2026-06-12', $window['from']->format('Y-m-d'));
        self::assertSame('2026-06-12', $window['to']->format('Y-m-d'));
        self::assertTrue($window['from'] <= $window['to']);
    }

    public function testWindowForFilterLastWeek(): void
    {
        $window = FridayWindow::windowForFilter('last-week', self::nyDate('2026-06-16'));

        self::assertSame('2026-06-05', $window['from']->format('Y-m-d'));
        self::assertSame('2026-06-11', $window['to']->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function twoWeeksSpellingProvider(): iterable
    {
        yield 'two-weeks' => ['two-weeks'];
        yield 'two-weeks-ago' => ['two-weeks-ago'];
    }

    #[DataProvider('twoWeeksSpellingProvider')]
    public function testWindowForFilterTwoWeeksAcceptsBothSpellings(string $filter): void
    {
        $window = FridayWindow::windowForFilter($filter, self::nyDate('2026-06-16'));

        self::assertSame('2026-05-29', $window['from']->format('Y-m-d'));
        self::assertSame('2026-06-04', $window['to']->format('Y-m-d'));
    }

    public function testAllWeeksSinceSpansEpochToCurrentFridayNewestFirst(): void
    {
        $today = self::nyDate('2026-06-16'); // Tuesday
        $weeks = FridayWindow::allWeeksSince($today);

        self::assertNotEmpty($weeks);
        self::assertSame('2026-06-12', $weeks[0]->format('Y-m-d'));
        self::assertSame(FridayWindow::ARCHIVE_EPOCH, $weeks[count($weeks) - 1]->format('Y-m-d'));

        // Newest first, all Fridays, exactly 7 days apart.
        $previous = null;
        foreach ($weeks as $week) {
            self::assertSame('5', $week->format('N'), $week->format('Y-m-d') . ' is not a Friday');
            if ($previous !== null) {
                self::assertSame(7, $previous->diff($week)->days);
                self::assertTrue($week < $previous, 'weeks must be newest first');
            }
            $previous = $week;
        }

        // 2015-11-06 .. 2026-06-12 inclusive.
        $expectedCount = (int) (self::nyDate(FridayWindow::ARCHIVE_EPOCH)->diff(self::nyDate('2026-06-12'))->days / 7) + 1;
        self::assertCount($expectedCount, $weeks);
    }

    public function testArchiveEpochIsAFriday(): void
    {
        self::assertSame('5', self::nyDate(FridayWindow::ARCHIVE_EPOCH)->format('N'));
    }

    public function testLegacyTuesdaySidebarDatesRoundTripIntoTheArchive(): void
    {
        // The legacy sidebar generated Tuesday-cadence dates starting at
        // 2015-11-10. The /date/ 301 redirect maps each through
        // fridayOnOrBefore(); every target must be >= ARCHIVE_EPOCH so the
        // redirect target always validates.
        $epoch = self::nyDate(FridayWindow::ARCHIVE_EPOCH);
        $today = self::nyDate('2026-06-12');

        $tuesday = self::nyDate('2015-11-10');
        while ($tuesday <= $today) {
            $friday = FridayWindow::fridayOnOrBefore($tuesday);

            self::assertSame('5', $friday->format('N'));
            self::assertTrue(
                $friday >= $epoch,
                sprintf('%s maps to %s, before the archive epoch', $tuesday->format('Y-m-d'), $friday->format('Y-m-d')),
            );

            $tuesday = $tuesday->modify('+7 days');
        }

        // The very first legacy Tuesday lands exactly on the epoch.
        self::assertSame(
            FridayWindow::ARCHIVE_EPOCH,
            FridayWindow::fridayOnOrBefore(self::nyDate('2015-11-10'))->format('Y-m-d'),
        );
    }
}
