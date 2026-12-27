<?php

declare(strict_types=1);

namespace App\Modules\HolidayGroup\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;

/** Holiday group business rules. Knows nothing about HTTP or JSON files. */
final class HolidayGroupService
{
    public const NAME_MAX_LENGTH = 100;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public const MIN_YEAR = 1000;

    public const MAX_YEAR = 9999;

    public function __construct(
        private readonly RepositoryInterface $groups,
        private readonly RepositoryInterface $holidays,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->groups->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->groups->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // A name already used in that year is refused by the repository itself.
        return $this->integrity->run(fn (): array => $this->groups->create($this->validate($input)));
    }

    /**
     * Replaces the whole group: a description that is left out becomes null.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            $current = $this->get($id);
            $data = $this->validate($input);

            // Otherwise its holidays would start outside the group's year.
            if ($data['year'] !== $current['year'] && $this->hasHolidays($id)) {
                throw new ConflictException('A holiday group with holidays cannot change its year.');
            }

            return $this->groups->update($id, $data) ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            $this->get($id);

            if ($this->hasHolidays($id)) {
                throw new ConflictException('This holiday group still has holidays.');
            }

            if (!$this->groups->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    private function hasHolidays(int $groupId): bool
    {
        foreach ($this->holidays->findAll() as $holiday) {
            if (($holiday['holidayGroupId'] ?? null) === $groupId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, year: int, description: string|null}
     */
    private function validate(array $input): array
    {
        foreach (['name', 'description'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $data = Validator::validate($input, [
            'name' => [Rule::required(), Rule::string(), Rule::maxLength(self::NAME_MAX_LENGTH)],
            'year' => [Rule::required(), Rule::integer(), Rule::min(self::MIN_YEAR), Rule::max(self::MAX_YEAR)],
            'description' => [Rule::string(), Rule::maxLength(self::DESCRIPTION_MAX_LENGTH)],
        ]);

        return [
            'name' => $data['name'],
            'year' => $data['year'],
            'description' => $data['description'] ?? null,
        ];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Holiday group not found.');
    }
}
