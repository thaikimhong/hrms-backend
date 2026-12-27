<?php

declare(strict_types=1);

namespace App\Modules\LeaveRequest;

use DateTimeImmutable;
use DateTimeZone;

/** Counts the working days of a leave period. */
final class LeaveDays
{
    /**
     * Days from startDate to endDate, both included, that are not a Saturday, a
     * Sunday or a public holiday. Each day is looked at once, so a holiday on a
     * weekend is not subtracted twice.
     *
     * @param list<array<string, mixed>> $holidays Holiday records, from any group
     */
    public static function count(string $startDate, string $endDate, array $holidays): int
    {
        // UTC has no daylight saving, so "+1 day" is always the next date.
        $utc = new DateTimeZone('UTC');
        $day = new DateTimeImmutable($startDate, $utc);
        $last = new DateTimeImmutable($endDate, $utc);
        $count = 0;

        for (; $day <= $last; $day = $day->modify('+1 day')) {
            // ISO day of week: 6 is Saturday, 7 is Sunday.
            if ((int) $day->format('N') < 6 && !self::isHoliday($day->format('Y-m-d'), $holidays)) {
                $count++;
            }
        }

        return $count;
    }

    /** @param list<array<string, mixed>> $holidays */
    private static function isHoliday(string $date, array $holidays): bool
    {
        foreach ($holidays as $holiday) {
            // Records from Phase 11 that are not migrated yet have only "date".
            if (($holiday['fromDate'] ?? $holiday['date']) <= $date && $date <= ($holiday['toDate'] ?? $holiday['date'])) {
                return true;
            }
        }

        return false;
    }
}
