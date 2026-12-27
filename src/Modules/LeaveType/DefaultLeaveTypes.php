<?php

declare(strict_types=1);

namespace App\Modules\LeaveType;

use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Modules\LeaveType\Services\LeaveTypeService;

/** The leave types a new installation starts with. */
final class DefaultLeaveTypes
{
    /** name => [isPaid, description] */
    private const TYPES = [
        'Annual Leave' => [true, 'Paid yearly leave.'],
        'Sick Leave' => [true, 'Illness or medical care.'],
        'Unpaid Leave' => [false, 'Leave without pay.'],
    ];

    public function __construct(
        private readonly LeaveTypeService $service,
        private readonly RepositoryInterface $leaveTypes,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<string> Names of those created by this run. Existing ones are not changed. */
    public function seed(): array
    {
        return $this->integrity->run(function (): array {
            $existing = array_map(mb_strtolower(...), array_column($this->leaveTypes->findAll(), 'name'));
            $created = [];

            foreach (self::TYPES as $name => [$isPaid, $description]) {
                if (!in_array(mb_strtolower($name), $existing, true)) {
                    $this->service->create(compact('name', 'description', 'isPaid') + ['requiresApproval' => true]);
                    $created[] = $name;
                }
            }

            return $created;
        });
    }
}
