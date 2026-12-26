<?php

declare(strict_types=1);

namespace App\Modules\Holiday\Services;

use App\Core\NotFoundException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;

/** Holiday business rules. Knows nothing about HTTP or JSON files. */
final class HolidayService
{
    public const NAME_MAX_LENGTH = 100;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly RepositoryInterface $holidays,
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
        // A date that is already taken is refused by the repository itself.
        return $this->integrity->run(function () use ($input): array {
            $now = date(DATE_ATOM);

            return $this->holidays->create($this->validate($input) + ['createdAt' => $now, 'updatedAt' => $now]);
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
            $data = $this->validate($input) + ['updatedAt' => date(DATE_ATOM)];

            return $this->holidays->update($id, $data) ?? throw $this->notFound();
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

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, date: string, description: string|null}
     */
    private function validate(array $input): array
    {
        foreach (['name', 'date', 'description'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $data = Validator::validate($input, [
            'name' => [Rule::required(), Rule::string(), Rule::maxLength(self::NAME_MAX_LENGTH)],
            'date' => [Rule::required(), Rule::date()],
            'description' => [Rule::string(), Rule::maxLength(self::DESCRIPTION_MAX_LENGTH)],
        ]);

        return [
            'name' => $data['name'],
            'date' => $data['date'],
            'description' => $data['description'] ?? null,
        ];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Holiday not found.');
    }
}
