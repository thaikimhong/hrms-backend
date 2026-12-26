<?php

/**
 * One side of a race. Usage: php integrity.php <directory> first|second <action>
 * "first" pauses between its check and its write; "second" acts during that pause.
 * The ids used here are set up by the tests.
 */

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\Autoloader;
use App\Modules\Auth\Services\SessionService;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Holiday\Services\HolidayService;
use App\Modules\HolidayGroup\Services\HolidayGroupService;
use App\Modules\Position\Services\PositionService;
use App\Modules\LeaveRequest\Services\LeaveRequestService;
use App\Modules\LeaveType\Services\LeaveTypeService;
use App\Modules\User\Services\UserService;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__, 2) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__, 2) . '/src');
require __DIR__ . '/database.php';
require __DIR__ . '/PausingRepository.php';

[, $directory, $order, $action] = $argv;
$repositories = repositories();
$signal = "$directory/paused";

$store = [
    'departments' => $repositories->departments(),
    'positions' => $repositories->positions(),
    'users' => $repositories->users(),
    'roles' => $repositories->roles(),
    'holidayGroups' => $repositories->holidayGroups(),
    'holidays' => $repositories->holidays(),
    'leaveTypes' => $repositories->leaveTypes(),
    'leaveRequests' => $repositories->leaveRequests(),
];

// The read that is the last check before each action writes.
$pauses = [
    'delete-department' => ['positions', 'findAll'],
    'create-position' => ['departments', 'findById'],
    'move-position' => ['departments', 'findById'],
    'delete-position' => ['users', 'findAll'],
    'create-user' => ['positions', 'findById'],
    'move-user' => ['positions', 'findById'],
    'move-back' => ['positions', 'findById'],
    'delete-user' => ['departments', 'findAll'],
    'assign-manager' => ['users', 'findById'],
    'terminate-manager' => ['positions', 'findById'],
    'demote-manager' => ['positions', 'findById'],
    'create-holiday' => ['holidays', 'findAll'],
    'request-leave' => ['leaveRequests', 'findAll'],
    'delete-leave-type' => ['leaveRequests', 'findAll'],
    'approve-leave' => ['leaveRequests', 'findById'],
    'reject-leave' => ['leaveRequests', 'findById'],
    'cancel-leave' => ['leaveRequests', 'findById'],
    'move-holiday' => ['holidays', 'findAll'],
    'delete-holiday-group' => ['holidays', 'findAll'],
    'change-group-year' => ['holidays', 'findAll'],
];

// e.g. "demote-admin-2": what is done to which user. The last check is a read of all users.
$adminAction = preg_match('/^(demote|terminate|delete)-admin-([12])$/', $action, $admin) === 1;
if ($adminAction) {
    $pauses[$action] = ['users', 'findAll'];
}

if ($order === 'first') {
    [$collection, $method] = $pauses[$action];
    $store[$collection] = new PausingRepository($store[$collection], $signal, $method);
} else {
    for ($waited = 0; !file_exists($signal); $waited++) {
        if ($waited > 5000) {
            fwrite(STDERR, 'The first process never paused.');
            exit(1);
        }
        usleep(1000);
        clearstatcache();
    }
}

$lock = $repositories->integrityLock();
$departments = new DepartmentService($store['departments'], $store['positions'], $store['users'], $store['roles'], $lock);
$positions = new PositionService($store['positions'], $store['departments'], $store['users'], $lock);
$users = new UserService($store['users'], $store['roles'], $store['departments'], $store['positions'], new SessionService($repositories->sessions()), $lock, $store['leaveRequests']);

$user = static fn (int $departmentId, int $positionId): array => [
    'name' => 'Racer', 'email' => 'racer@example.com', 'password' => 'password123', 'roleId' => 2,
    'departmentId' => $departmentId, 'positionId' => $positionId,
    'baseSalary' => 1, 'hireDate' => '2026-01-01', 'status' => 'ACTIVE',
];

$groups = new HolidayGroupService($store['holidayGroups'], $store['holidays'], $lock);
$holidays = new HolidayService($store['holidays'], $store['holidayGroups'], $lock);

$leaveTypes = new LeaveTypeService($store['leaveTypes'], $lock, $store['leaveRequests']);
$leaveRequests = new LeaveRequestService(
    $store['leaveRequests'], $store['users'], $store['departments'], $store['leaveTypes'], $store['holidays'], $lock,
);
$requester = new AuthenticatedUser(1, 'EMPLOYEE', 0);
// approveBy is a foreign key, so whoever decides must be a stored user.
$decider = new AuthenticatedUser(2, 'ADMIN', 0);

$changeAdmin = static function (string $what, int $id) use ($users, $user): void {
    $changes = $what === 'demote' ? ['roleId' => 3] : ['roleId' => 1, 'status' => 'TERMINATED'];

    $what === 'delete'
        ? $users->delete($id)
        : $users->replace($id, $changes + ['email' => "admin$id@example.com"] + $user(1, 1));
};

try {
    $adminAction ? $changeAdmin($admin[1], (int) $admin[2]) : match ($action) {
        'delete-department' => $departments->delete(1),
        'request-leave' => $leaveRequests->create($requester, ['leaveTypeId' => 1, 'startDate' => '2027-05-03', 'endDate' => '2027-05-07', 'reason' => 'Race']),
        'delete-leave-type' => $leaveTypes->delete(1),
        'approve-leave' => $leaveRequests->approve($decider, 1),
        'reject-leave' => $leaveRequests->reject($decider, 1),
        'cancel-leave' => $leaveRequests->cancel($requester, 1),
        'create-holiday' => $holidays->create(['holidayGroupId' => 1, 'name' => 'New', 'fromDate' => '2027-05-01', 'toDate' => '2027-05-02']),
        'move-holiday' => $holidays->replace(1, ['holidayGroupId' => 1, 'name' => 'Moved', 'fromDate' => '2027-05-02', 'toDate' => '2027-05-03']),
        'delete-holiday-group' => $groups->delete(1),
        'change-group-year' => $groups->replace(1, ['name' => 'Public', 'year' => 2028]),
        'create-position' => $positions->create(['name' => 'Clerk', 'departmentId' => 1]),
        'move-position' => $positions->replace(1, ['name' => 'Clerk', 'departmentId' => 1]),
        'delete-position' => $positions->delete(1),
        'create-user' => $users->create($user(1, 1)),
        'move-user' => $users->replace(1, $user(2, 2)),
        'move-back' => $users->replace(1, $user(1, 1)),
        'delete-user' => $users->delete(1),
        'assign-manager' => $departments->replace(1, ['name' => 'IT', 'managerId' => 1]),
        'terminate-manager' => $users->replace(1, ['status' => 'TERMINATED'] + $user(1, 1)),
        'demote-manager' => $users->replace(1, ['roleId' => 3] + $user(1, 1)),
    };
    echo "$action:ok";
} catch (Exception $e) {
    echo "$action:" . basename(str_replace('\\', '/', $e::class));
}
