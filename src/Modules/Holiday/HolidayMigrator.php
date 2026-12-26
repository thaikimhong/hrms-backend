<?php

declare(strict_types=1);

namespace App\Modules\Holiday;

use App\Core\Storage\IntegrityLock;
use App\Core\Storage\JsonRepository;
use App\Core\Storage\RepositoryInterface;

/**
 * Converts Phase 11 holidays, which have a single "date", to fromDate, toDate,
 * numberOfDays and holidayGroupId. Ids and all other values are kept.
 *
 * Safe to run again: converted records are left alone, and groups are reused.
 */
final class HolidayMigrator
{
    public function __construct(
        private readonly JsonRepository $holidays,
        private readonly RepositoryInterface $groups,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return int How many holidays were converted. */
    public function run(): int
    {
        return $this->integrity->run(function (): int {
            $old = array_filter($this->holidays->findAll(), static fn (array $h): bool => array_key_exists('date', $h));

            if ($old === []) {
                return 0;
            }

            // Groups first: if this stops halfway, the holidays are still untouched.
            $groupIds = [];
            foreach ($old as $holiday) {
                $year = (int) substr($holiday['fromDate'] ?? $holiday['date'], 0, 4);
                $groupIds[$year] ??= $this->groupFor($year);
            }

            $this->holidays->rewrite(static function (array $holiday) use ($groupIds): array {
                if (!array_key_exists('date', $holiday)) {
                    return $holiday;
                }

                // A record replaced before the migration already has the new dates.
                $from = $holiday['fromDate'] ?? $holiday['date'];
                $to = $holiday['toDate'] ?? $holiday['date'];

                return [
                    'id' => $holiday['id'],
                    'holidayGroupId' => $holiday['holidayGroupId'] ?? $groupIds[(int) substr($from, 0, 4)],
                    'name' => $holiday['name'],
                    'fromDate' => $from,
                    'toDate' => $to,
                    'numberOfDays' => Services\HolidayService::countDays($from, $to),
                    'description' => $holiday['description'] ?? null,
                    'createdAt' => $holiday['createdAt'],
                    'updatedAt' => $holiday['updatedAt'],
                ];
            });

            return count($old);
        });
    }

    private function groupFor(int $year): int
    {
        $name = "Holidays $year";

        foreach ($this->groups->findAll() as $group) {
            if ($group['year'] === $year && strcasecmp($group['name'], $name) === 0) {
                return $group['id'];
            }
        }

        return $this->groups->create([
            'name' => $name,
            'year' => $year,
            'description' => 'Created by the holiday migration.',
        ])['id'];
    }
}
