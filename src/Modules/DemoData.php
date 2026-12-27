<?php

declare(strict_types=1);

namespace App\Modules;

use App\Core\Storage\RepositoryInterface;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Holiday\Services\HolidayService;
use App\Modules\HolidayGroup\Services\HolidayGroupService;
use App\Modules\Position\Services\PositionService;

/**
 * Sample departments, positions and holidays to try the API with. No users: an
 * account needs a password, and none is ever written into the code.
 * Safe to run again: what already exists, by name, is left alone.
 */
final class DemoData
{
    private const YEAR = 2027;

    private const DEPARTMENTS = [
        'Engineering' => ['Backend Developer', 'QA Engineer'],
        'Human Resources' => ['HR Officer'],
    ];

    /** name => date. Only fixed-date holidays, so that they stay right in any year. */
    private const HOLIDAYS = [
        'International New Year' => '01-01',
        'International Workers\' Day' => '05-01',
        'Independence Day' => '11-09',
    ];

    public function __construct(private readonly Repositories $repositories)
    {
    }

    /** @return int How many records this run created */
    public function seed(): int
    {
        $lock = $this->repositories->integrityLock();

        return $lock->run(function () use ($lock): int {
            $r = $this->repositories;
            $departments = new DepartmentService($r->departments(), $r->positions(), $r->users(), $r->roles(), $lock);
            $positions = new PositionService($r->positions(), $r->departments(), $r->users(), $lock);
            $groups = new HolidayGroupService($r->holidayGroups(), $r->holidays(), $lock);
            $holidays = new HolidayService($r->holidays(), $r->holidayGroups(), $lock);
            $created = 0;

            foreach (self::DEPARTMENTS as $departmentName => $positionNames) {
                $departmentId = $this->findId($r->departments(), ['name' => $departmentName]);

                if ($departmentId === null) {
                    $departmentId = $departments->create(['name' => $departmentName])['id'];
                    $created++;
                }

                foreach ($positionNames as $name) {
                    if ($this->findId($r->positions(), ['name' => $name, 'departmentId' => $departmentId]) === null) {
                        $positions->create(['name' => $name, 'departmentId' => $departmentId]);
                        $created++;
                    }
                }
            }

            $group = ['name' => 'Public Holidays ' . self::YEAR, 'year' => self::YEAR];
            $groupId = $this->findId($r->holidayGroups(), $group);

            if ($groupId === null) {
                $groupId = $groups->create($group)['id'];
                $created++;
            }

            foreach (self::HOLIDAYS as $name => $day) {
                $date = self::YEAR . "-$day";

                // Skipped if any holiday already covers the day, since two may not overlap.
                $taken = array_filter(
                    $r->holidays()->findAll(),
                    static fn (array $h): bool => $h['fromDate'] <= $date && $date <= $h['toDate'],
                );

                if ($taken === []) {
                    $holidays->create(['holidayGroupId' => $groupId, 'name' => $name, 'fromDate' => $date, 'toDate' => $date]);
                    $created++;
                }
            }

            return $created;
        });
    }

    /** @param array<string, int|string> $match */
    private function findId(RepositoryInterface $repository, array $match): ?int
    {
        foreach ($repository->findAll() as $record) {
            foreach ($match as $field => $value) {
                $same = is_string($value)
                    ? mb_strtolower($record[$field]) === mb_strtolower($value)
                    : $record[$field] === $value;

                if (!$same) {
                    continue 2;
                }
            }

            return $record['id'];
        }

        return null;
    }
}
