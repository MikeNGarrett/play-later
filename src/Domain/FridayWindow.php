<?php

declare(strict_types=1);

namespace PlayLater\Domain;

/**
 * Date-only "release week" math anchored to Fridays in America/New_York.
 *
 * All returned dates are midnight America/New_York. fridayOnOrBefore()
 * returns the input date itself when it is already a Friday — the legacy
 * implementation subtracted 86400 seconds first, which made the homepage
 * empty every Friday; that bug is the thing being fixed here.
 */
final class FridayWindow
{
    public const string ARCHIVE_EPOCH = '2015-11-06'; // a Friday

    public const string TIMEZONE = 'America/New_York';

    private const int FRIDAY = 5; // ISO-8601 day of week

    private function __construct() {}

    public static function fridayOnOrBefore(\DateTimeImmutable $d): \DateTimeImmutable
    {
        $day = self::normalize($d);
        $daysBack = ((int) $day->format('N') - self::FRIDAY + 7) % 7;

        return $daysBack === 0 ? $day : $day->modify(sprintf('-%d days', $daysBack));
    }

    /**
     * The full release week containing $d: [Friday, Friday + 6 days].
     *
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}
     */
    public static function weekOf(\DateTimeImmutable $d): array
    {
        $friday = self::fridayOnOrBefore($d);

        return [
            'from' => $friday,
            'to' => $friday->modify('+6 days'),
        ];
    }

    /**
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}
     */
    public static function windowForFilter(?string $filter, \DateTimeImmutable $today): array
    {
        $today = self::normalize($today);
        $currentFriday = self::fridayOnOrBefore($today);

        return match ($filter) {
            'last-week' => self::weekOf($currentFriday->modify('-7 days')),
            'two-weeks', 'two-weeks-ago' => self::weekOf($currentFriday->modify('-14 days')),
            default => ['from' => $currentFriday, 'to' => $today],
        };
    }

    /**
     * Every release Friday from ARCHIVE_EPOCH up to fridayOnOrBefore($today),
     * newest first.
     *
     * @return list<\DateTimeImmutable>
     */
    public static function allWeeksSince(\DateTimeImmutable $today): array
    {
        $epoch = self::normalize(new \DateTimeImmutable(self::ARCHIVE_EPOCH, new \DateTimeZone(self::TIMEZONE)));
        $friday = self::fridayOnOrBefore($today);

        $weeks = [];
        while ($friday >= $epoch) {
            $weeks[] = $friday;
            $friday = $friday->modify('-7 days');
        }

        return $weeks;
    }

    /**
     * Reduce to a date-only value: midnight in America/New_York.
     */
    private static function normalize(\DateTimeImmutable $d): \DateTimeImmutable
    {
        return $d->setTimezone(new \DateTimeZone(self::TIMEZONE))->setTime(0, 0, 0);
    }
}
