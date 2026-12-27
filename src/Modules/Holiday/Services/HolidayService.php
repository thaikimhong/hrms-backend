<?php

declare(strict_types=1);

namespace App\Modules\Holiday\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Holiday business rules. Knows nothing about HTTP or JSON files.
 *
 * A holiday covers fromDate to toDate, both included. No two holidays may share a
 * day. A repository cannot declare that rule, so it is checked here: every write
 * must stay inside the integrity lock.
 */
final class HolidayService
{
    public const NAME_MAX_LENGTH = 100;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly RepositoryInterface $holidays,
        private readonly RepositoryInterface $groups,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->holidays->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->holidays->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        return $this->integrity->run(function () use ($input): array {
            $data = $this->validate($input);
            $this->assertNoOverlap($data['fromDate'], $data['toDate'], null);
            $now = date(DATE_ATOM);

            return $this->holidays->create($data + ['createdAt' => $now, 'updatedAt' => $now]);
        });
    }

    /**
     * Replaces the whole holiday: a description that is left out becomes null.
     * createdAt keeps its value.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            // A missing holiday is reported before any problem with the input.
            $this->get($id);
            $data = $this->validate($input);
            $this->assertNoOverlap($data['fromDate'], $data['toDate'], $id);

            return $this->holidays->update($id, $data + ['updatedAt' => date(DATE_ATOM)])
                ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            if (!$this->holidays->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    private function assertNoOverlap(string $fromDate, string $toDate, ?int $exceptId): void
    {
        foreach ($this->holidays->findAll() as $other) {
            // Records from Phase 11 that are not migrated yet have only "date".
            $otherFrom = $other['fromDate'] ?? $other['date'];
            $otherTo = $other['toDate'] ?? $other['date'];

            // YYYY-MM-DD text sorts in date order. Two ranges share a day when
            // each one starts no later than the other ends.
            if ($other['id'] !== $exceptId && $fromDate <= $otherTo && $otherFrom <= $toDate) {
                throw new ConflictException("These dates overlap the holiday with id {$other['id']}.");
            }
        }
    }

    /**
     * Must run inside the integrity lock, so that the group cannot disappear or
     * change its year between these checks and the write. numberOfDays is always
     * calculated here; a value sent by the client is ignored.
     *
     * @param array<string, mixed> $input
     * @return array{holidayGroupId: int, name: string, fromDate: string, toDate: string, numberOfDays: int, description: string|null}
     */
    private function validate(array $input): array
    {
        foreach (['name', 'fromDate', 'toDate', 'description'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $data = Validator::validate($input, [
            'holidayGroupId' => [Rule::required(), Rule::integer()],
            'name' => [Rule::required(), Rule::string(), Rule::maxLength(self::NAME_MAX_LENGTH)],
            'fromDate' => [Rule::required(), Rule::date()],
            'toDate' => [Rule::required(), Rule::date()],
            'description' => [Rule::string(), Rule::maxLength(self::DESCRIPTION_MAX_LENGTH)],
        ]);

        if ($data['fromDate'] > $data['toDate']) {
            throw new ValidationException(['toDate' => 'Must not be before fromDate.']);
        }

        $group = $this->groups->findById($data['holidayGroupId'])
            ?? throw new ValidationException(['holidayGroupId' => 'No holiday group with this id exists.']);

        // Only the start is checked, so a break over New Year can belong to the earlier year.
        if ((int) substr($data['fromDate'], 0, 4) !== $group['year']) {
            throw new ValidationException(['fromDate' => "Must be in the holiday group's year, {$group['year']}."]);
        }

        return [
            'holidayGroupId' => $data['holidayGroupId'],
            'name' => $data['name'],
            'fromDate' => $data['fromDate'],
            'toDate' => $data['toDate'],
            'numberOfDays' => self::countDays($data['fromDate'], $data['toDate']),
            'description' => $data['description'] ?? null,
        ];
    }

    /** Calendar days, both ends included: weekends count. */
    public static function countDays(string $fromDate, string $toDate): int
    {
        // UTC has no daylight saving, so every day is the same length.
        $utc = new DateTimeZone('UTC');

        return (new DateTimeImmutable($fromDate, $utc))->diff(new DateTimeImmutable($toDate, $utc))->days + 1;
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Holiday not found.');
    }
}
