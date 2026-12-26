<?php

declare(strict_types=1);

namespace App\Modules\LeaveRequest\Services;

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\AuthorizationException;
use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;
use App\Modules\Department\ManagedDepartment;
use App\Modules\LeaveRequest\LeaveDays;
use App\Modules\Role\Role;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Leave request business rules. Knows nothing about HTTP or JSON files.
 *
 * PENDING becomes APPROVED, REJECTED or CANCELLED, and those three are final.
 * Every write runs inside the integrity lock together with its checks.
 */
final class LeaveRequestService
{
    public const PENDING = 'PENDING';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    public const REASON_MAX_LENGTH = 500;

    /** Calendar days, both ends included. Also bounds the work of counting them. */
    public const MAX_PERIOD_DAYS = 366;

    public function __construct(
        private readonly RepositoryInterface $requests,
        private readonly RepositoryInterface $users,
        private readonly RepositoryInterface $departments,
        private readonly RepositoryInterface $leaveTypes,
        private readonly RepositoryInterface $holidays,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /**
     * ADMIN: all. MANAGER: their own and their department's. EMPLOYEE: their own.
     *
     * @return list<array<string, mixed>>
     */
    public function list(AuthenticatedUser $actor): array
    {
        $all = $this->requests->findAll();

        if ($actor->role === Role::ADMIN) {
            return $all;
        }

        $visible = [$actor->id => true] + $this->managedUserIds($actor);

        return array_values(array_filter($all, static fn (array $r): bool => isset($visible[$r['userId']])));
    }

    /**
     * A refusal does not say whether the request exists.
     *
     * @return array<string, mixed>
     */
    public function get(AuthenticatedUser $actor, int $id): array
    {
        $request = $this->requests->findById($id);

        if ($actor->role === Role::ADMIN) {
            return $request ?? throw $this->notFound();
        }

        if ($request === null
            || ($request['userId'] !== $actor->id && !isset($this->managedUserIds($actor)[$request['userId']]))
        ) {
            throw new AuthorizationException();
        }

        return $request;
    }

    /**
     * The requester is always the signed-in user. userId, status and totalDays
     * sent by the client are ignored.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(AuthenticatedUser $actor, array $input): array
    {
        return $this->integrity->run(function () use ($actor, $input): array {
            $data = $this->validate($input);
            $user = $this->users->findById($actor->id);

            // Deleted or terminated after the token was checked.
            if ($user === null || ($user['status'] ?? null) === 'TERMINATED') {
                throw new ValidationException(['userId' => 'This user cannot request leave.']);
            }

            if ($this->leaveTypes->findById($data['leaveTypeId']) === null) {
                throw new ValidationException(['leaveTypeId' => 'No leave type with this id exists.']);
            }

            $totalDays = LeaveDays::count($data['startDate'], $data['endDate'], $this->holidays->findAll());

            if ($totalDays === 0) {
                throw new ValidationException(['endDate' => 'The period contains no working days.']);
            }

            $this->assertNoOverlap($actor->id, $data['startDate'], $data['endDate']);

            return $this->requests->create([
                'userId' => $actor->id,
                'leaveTypeId' => $data['leaveTypeId'],
                'startDate' => $data['startDate'],
                'endDate' => $data['endDate'],
                'totalDays' => $totalDays,
                'reason' => $data['reason'],
                'status' => self::PENDING,
                'approveBy' => null,
                'approveAt' => null,
            ]);
        });
    }

    /** @return array<string, mixed> */
    public function approve(AuthenticatedUser $actor, int $id): array
    {
        return $this->decide($actor, $id, self::APPROVED);
    }

    /** @return array<string, mixed> */
    public function reject(AuthenticatedUser $actor, int $id): array
    {
        return $this->decide($actor, $id, self::REJECTED);
    }

    /**
     * Only the requester, and only while nothing has been decided.
     *
     * @return array<string, mixed>
     */
    public function cancel(AuthenticatedUser $actor, int $id): array
    {
        return $this->integrity->run(function () use ($actor, $id): array {
            // Someone who may not even see the request learns nothing about it.
            if ($this->get($actor, $id)['userId'] !== $actor->id) {
                throw new AuthorizationException('Only the requester can cancel a leave request.');
            }

            return $this->leavePending($id, ['status' => self::CANCELLED], 'cancelled');
        });
    }

    /**
     * ADMIN: any request. MANAGER: their department's. Nobody: their own.
     * approveBy and approveAt record who decided, for a rejection too.
     *
     * @return array<string, mixed>
     */
    private function decide(AuthenticatedUser $actor, int $id, string $status): array
    {
        return $this->integrity->run(function () use ($actor, $id, $status): array {
            $request = $this->get($actor, $id);

            if ($request['userId'] === $actor->id) {
                throw new AuthorizationException('You cannot approve or reject your own leave request.');
            }

            // The route already stops employees; this holds even without it.
            if ($actor->role !== Role::ADMIN && $actor->role !== Role::MANAGER) {
                throw new AuthorizationException();
            }

            return $this->leavePending(
                $id,
                ['status' => $status, 'approveBy' => $actor->id, 'approveAt' => date(DATE_ATOM)],
                'approved or rejected',
            );
        });
    }

    /**
     * The only way a status changes, so a decision is never overwritten.
     *
     * @param array<string, scalar|null> $changes
     * @return array<string, mixed>
     */
    private function leavePending(int $id, array $changes, string $action): array
    {
        $current = $this->requests->findById($id) ?? throw $this->notFound();

        if ($current['status'] !== self::PENDING) {
            throw new ConflictException("Only a pending leave request can be $action.");
        }

        return $this->requests->updateIfMatches($id, ['status' => self::PENDING], $changes)
            ?? throw $this->notFound();
    }

    /**
     * Ids of the users in the department the actor manages, as array keys.
     *
     * @return array<int, true>
     */
    private function managedUserIds(AuthenticatedUser $actor): array
    {
        if ($actor->role !== Role::MANAGER) {
            return [];
        }

        $departmentId = ManagedDepartment::idFor($this->departments, $actor->id);
        $ids = [];

        foreach ($departmentId === null ? [] : $this->users->findAll() as $user) {
            if (($user['departmentId'] ?? null) === $departmentId) {
                $ids[$user['id']] = true;
            }
        }

        return $ids;
    }

    /** Pending and approved requests block their dates; rejected and cancelled do not. */
    private function assertNoOverlap(int $userId, string $startDate, string $endDate): void
    {
        foreach ($this->requests->findAll() as $other) {
            if ($other['userId'] === $userId
                && in_array($other['status'], [self::PENDING, self::APPROVED], true)
                && $startDate <= $other['endDate']
                && $other['startDate'] <= $endDate
            ) {
                throw new ConflictException("These dates overlap your leave request with id {$other['id']}.");
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{leaveTypeId: int, startDate: string, endDate: string, reason: string}
     */
    private function validate(array $input): array
    {
        foreach (['startDate', 'endDate', 'reason'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $data = Validator::validate($input, [
            'leaveTypeId' => [Rule::required(), Rule::integer()],
            'startDate' => [Rule::required(), Rule::date()],
            'endDate' => [Rule::required(), Rule::date()],
            'reason' => [Rule::required(), Rule::string(), Rule::maxLength(self::REASON_MAX_LENGTH)],
        ]);

        if ($data['startDate'] > $data['endDate']) {
            throw new ValidationException(['endDate' => 'Must not be before startDate.']);
        }

        $utc = new DateTimeZone('UTC');
        $days = (new DateTimeImmutable($data['startDate'], $utc))->diff(new DateTimeImmutable($data['endDate'], $utc))->days + 1;

        if ($days > self::MAX_PERIOD_DAYS) {
            throw new ValidationException(['endDate' => 'A request may cover at most ' . self::MAX_PERIOD_DAYS . ' days.']);
        }

        return $data;
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Leave request not found.');
    }
}
