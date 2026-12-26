<?php

declare(strict_types=1);

namespace App\Modules\LeaveType\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;

/**
 * Leave type business rules. Knows nothing about HTTP or JSON files.
 * isPaid and requiresApproval are only stored; nothing acts on them yet.
 */
final class LeaveTypeService
{
    public const NAME_MAX_LENGTH = 100;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly RepositoryInterface $leaveTypes,
        private readonly IntegrityLock $integrity,
        private readonly RepositoryInterface $leaveRequests,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->leaveTypes->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->leaveTypes->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // A name that is already taken, in any letter case, is refused by the repository.
        return $this->integrity->run(function () use ($input): array {
            $now = date(DATE_ATOM);

            return $this->leaveTypes->create($this->validate($input) + ['createdAt' => $now, 'updatedAt' => $now]);
        });
    }

    /**
     * Replaces the whole leave type: a description that is left out becomes null.
     * createdAt keeps its value.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            // A missing leave type is reported before any problem with the input.
            $this->get($id);
            $data = $this->validate($input) + ['updatedAt' => date(DATE_ATOM)];

            return $this->leaveTypes->update($id, $data) ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            foreach ($this->leaveRequests->findAll() as $request) {
                if ($request['leaveTypeId'] === $id) {
                    throw new ConflictException('This leave type is used by leave requests.');
                }
            }

            if (!$this->leaveTypes->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, description: string|null, isPaid: bool, requiresApproval: bool}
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
            'description' => [Rule::string(), Rule::maxLength(self::DESCRIPTION_MAX_LENGTH)],
            'isPaid' => [Rule::required(), Rule::boolean()],
            'requiresApproval' => [Rule::required(), Rule::boolean()],
        ]);

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'isPaid' => $data['isPaid'],
            'requiresApproval' => $data['requiresApproval'],
        ];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Leave type not found.');
    }
}
