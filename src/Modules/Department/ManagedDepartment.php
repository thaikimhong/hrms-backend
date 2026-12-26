<?php

declare(strict_types=1);

namespace App\Modules\Department;

use App\Core\Storage\RepositoryInterface;

/** The one place that says which department a user manages (Department.managerId). */
final class ManagedDepartment
{
    /** @return int|null Null if the user manages none. */
    public static function idFor(RepositoryInterface $departments, int $userId): ?int
    {
        foreach ($departments->findAll() as $department) {
            if (($department['managerId'] ?? null) === $userId) {
                return $department['id'];
            }
        }

        return null;
    }
}
