<?php

declare(strict_types=1);

namespace App\Modules\Role\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;
use App\Modules\Role\Role;

/**
 * Role business rules. Permissions come from the three predefined names, which
 * therefore cannot be renamed or deleted. A role added here has no permissions of
 * its own: its users may do only what any signed-in user may.
 */
final class RoleService
{
    public const NAME_MAX_LENGTH = 20;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly RepositoryInterface $roles,
        private readonly RepositoryInterface $users,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->roles->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->roles->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // A name that is already taken, in any letter case, is refused by the repository.
        return $this->integrity->run(fn (): array => $this->roles->create($this->validate($input)));
    }

    /**
     * Replaces the whole role: a description that is left out becomes null.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            // A missing role is reported before any problem with the input.
            $current = $this->get($id);
            $data = $this->validate($input);

            if ($this->isPredefined($current) && $data['name'] !== $current['name']) {
                throw new ConflictException('A predefined role cannot be renamed.');
            }

            return $this->roles->update($id, $data) ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            if ($this->isPredefined($this->get($id))) {
                throw new ConflictException('A predefined role cannot be deleted.');
            }

            foreach ($this->users->findAll() as $user) {
                if ($user['roleId'] === $id) {
                    throw new ConflictException('This role is assigned to users.');
                }
            }

            if (!$this->roles->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    /** @param array<string, mixed> $role */
    private function isPredefined(array $role): bool
    {
        return in_array($role['name'], Role::PREDEFINED, true);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, description: string|null}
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
        ]);

        return ['name' => $data['name'], 'description' => $data['description'] ?? null];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Role not found.');
    }
}
