<?php

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\AuthorizationException;
use App\Modules\LeaveRequest\LeaveDays;
use App\Modules\LeaveRequest\Services\LeaveRequestService;
use App\Modules\Repositories;

// May 2027: the 3rd is a Monday, the 7th a Friday, the 8th and 9th a weekend.

/** @return array<string, mixed> */
function leaveBody(array $changes = []): array
{
    return $changes + ['leaveTypeId' => 1, 'startDate' => '2027-05-03', 'endDate' => '2027-05-07', 'reason' => 'Family trip'];
}

/**
 * secured() plus leave type 1 and user 5, who manages HR. Users: admin 1,
 * manager 2 (IT), employee 3 (IT), other 4 (HR), hrmanager 5 (HR).
 *
 * @return array{Closure, Repositories, array<string, string>} Tokens by user name
 */
function leaveApi(): array
{
    [$send, $repositories] = secured();
    $repositories->leaveTypes()->create(leaveTypeFixture(['name' => 'Annual', 'description' => null, 'isPaid' => true, 'requiresApproval' => true]));

    $hash = $repositories->users()->findById(1)['password'];
    $repositories->users()->create(userFixture([
        'name' => 'Hrmanager', 'email' => 'hrmanager@example.com', 'password' => $hash, 'phone' => null,
        'roleId' => 2, 'departmentId' => 2, 'positionId' => 2,
        'baseSalary' => 1000.0, 'hireDate' => '2026-01-01', 'status' => 'ACTIVE',
    ]));
    $repositories->departments()->update(2, ['managerId' => 5]);

    $tokens = [];
    foreach (['admin', 'manager', 'employee', 'other', 'hrmanager'] as $who) {
        $tokens[$who] = login($send, $who);
    }

    return [$send, $repositories, $tokens];
}

test('leave requests: create, then view in the own list and by id', function (): void {
    [$send, , $token] = leaveApi();
    assertSame([], $send('GET', '/api/v1/leave-requests', token: $token['employee'])->body['data']);

    $created = $send('POST', '/api/v1/leave-requests', leaveBody(['reason' => '  ទៅស្រុក  ']), $token['employee']);
    assertSame(201, $created->status);
    $record = [
        'id' => 1, 'userId' => 3, 'leaveTypeId' => 1, 'startDate' => '2027-05-03', 'endDate' => '2027-05-07',
        'totalDays' => 5, 'reason' => 'ទៅស្រុក', 'status' => 'PENDING', 'approveBy' => null, 'approveAt' => null,
    ];
    assertSame(['data' => $record], $created->body);
    assertSame([$record], $send('GET', '/api/v1/leave-requests', token: $token['employee'])->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/leave-requests/1', token: $token['employee'])->body);
});

test('leave requests: the client cannot choose the requester, total or status', function (): void {
    [$send, , $token] = leaveApi();
    $body = leaveBody(['userId' => 4, 'totalDays' => 99, 'status' => 'APPROVED', 'approveBy' => 3, 'approveAt' => 'x', 'id' => 9]);
    $record = $send('POST', '/api/v1/leave-requests', $body, $token['employee'])->body['data'];

    assertSame(
        [1, 3, 5, 'PENDING', null, null],
        [$record['id'], $record['userId'], $record['totalDays'], $record['status'], $record['approveBy'], $record['approveAt']],
    );
});

test('leave days: weekends and public holidays are not counted', function (): void {
    $holiday = static fn (string $from, string $to): array => ['fromDate' => $from, 'toDate' => $to];
    $cases = [
        ['2027-05-03', '2027-05-07', [], 5], // Monday to Friday
        ['2027-05-03', '2027-05-09', [], 5], // Monday to Sunday
        ['2027-05-07', '2027-05-10', [], 2], // Friday to Monday
        ['2027-05-08', '2027-05-09', [], 0], // Saturday and Sunday
        ['2027-05-03', '2027-05-03', [], 1],
        ['2027-05-03', '2027-05-07', [$holiday('2027-05-05', '2027-05-05')], 4], // a weekday holiday
        ['2027-05-07', '2027-05-10', [$holiday('2027-05-08', '2027-05-09')], 2], // a holiday on the weekend
        ['2027-05-03', '2027-05-14', [$holiday('2027-05-07', '2027-05-10')], 8], // a holiday across a weekend
        ['2027-05-03', '2027-05-07', [$holiday('2027-04-01', '2027-05-31')], 0],
        ['2027-05-03', '2027-05-07', [['date' => '2027-05-04']], 4], // not migrated yet
        ['2027-12-31', '2028-01-03', [], 2], // across a year
        ['2028-02-28', '2028-03-01', [], 3], // leap day
    ];

    foreach ($cases as [$start, $end, $holidays, $expected]) {
        assertSame([$start, $end, $expected], [$start, $end, LeaveDays::count($start, $end, $holidays)]);
    }
});

test('leave requests: the stored total uses holidays from every group', function (): void {
    [$send, , $token] = leaveApi();
    foreach ([['Public', '2027-05-04'], ['Company', '2027-05-06'], ['Weekend', '2027-05-08']] as $i => [$name, $date]) {
        $send('POST', '/api/v1/holiday-groups', ['name' => $name, 'year' => 2027], $token['admin']);
        $send('POST', '/api/v1/holidays', ['holidayGroupId' => $i + 1, 'name' => $name, 'fromDate' => $date, 'toDate' => $date], $token['admin']);
    }

    $record = $send('POST', '/api/v1/leave-requests', leaveBody(['endDate' => '2027-05-09']), $token['employee'])->body['data'];
    assertSame(3, $record['totalDays']);

    // The total is what it was when the request was made.
    $send('DELETE', '/api/v1/holidays/1', token: $token['admin']);
    assertSame(3, $send('GET', '/api/v1/leave-requests/1', token: $token['employee'])->body['data']['totalDays']);
});

test('leave requests: invalid input is 422 and nothing is saved', function (): void {
    [$send, $repositories, $token] = leaveApi();
    $repositories->holidayGroups()->create(['name' => 'Public', 'year' => 2027, 'description' => null]);
    $repositories->holidays()->create(holidayFixture(['fromDate' => '2027-06-07', 'toDate' => '2027-06-08']));
    $cases = [
        [[], ['leaveTypeId', 'startDate', 'endDate', 'reason']],
        [leaveBody(['leaveTypeId' => 99]), ['leaveTypeId']],
        [leaveBody(['leaveTypeId' => '1']), ['leaveTypeId']],
        [leaveBody(['reason' => '   ']), ['reason']],
        [leaveBody(['reason' => 5]), ['reason']],
        [leaveBody(['reason' => str_repeat('a', 501)]), ['reason']],
        [leaveBody(['startDate' => '2027-02-30']), ['startDate']],
        [leaveBody(['startDate' => '03-05-2027']), ['startDate']],
        [leaveBody(['endDate' => '2027-04-31']), ['endDate']],
        [leaveBody(['startDate' => '2027-05-08']), ['endDate']], // after endDate
        [leaveBody(['startDate' => '2027-05-08', 'endDate' => '2027-05-09']), ['endDate']], // weekend only
        [leaveBody(['startDate' => '2027-06-05', 'endDate' => '2027-06-08']), ['endDate']], // weekend and holiday
        [leaveBody(['endDate' => '2028-05-03']), ['endDate']], // 367 days
    ];

    foreach ($cases as [$body, $fields]) {
        $response = $send('POST', '/api/v1/leave-requests', $body, $token['employee']);
        assertSame([422, $fields], [$response->status, array_keys($response->body['error']['fields'])]);
    }

    assertSame([], $repositories->leaveRequests()->findAll());
    assertSame(201, $send('POST', '/api/v1/leave-requests', leaveBody(['endDate' => '2028-05-02']), $token['employee'])->status);
});

test('leave requests: a deleted or terminated employee cannot be referenced', function (): void {
    [, $repositories] = leaveApi();
    $service = new LeaveRequestService(
        $repositories->leaveRequests(), $repositories->users(), $repositories->departments(),
        $repositories->leaveTypes(), $repositories->holidays(), $repositories->integrityLock(),
    );
    $repositories->users()->update(3, ['status' => 'TERMINATED']);

    foreach ([3, 99] as $id) {
        $e = assertThrows(App\Core\Validation\ValidationException::class, fn () => $service->create(new AuthenticatedUser($id, 'EMPLOYEE', 0), leaveBody()));
        assertSame(['userId'], array_keys($e->errors));
    }
});

test('leave requests: pending and approved requests block their dates, for that employee only', function (): void {
    [$send, , $token] = leaveApi();
    $create = static fn (string $who, string $start, string $end): int =>
        $send('POST', '/api/v1/leave-requests', leaveBody(['startDate' => $start, 'endDate' => $end]), $token[$who])->status;

    assertSame(201, $create('employee', '2027-05-04', '2027-05-06'));
    foreach ([['04', '06'], ['03', '04'], ['06', '07'], ['05', '05'], ['03', '07']] as [$from, $to]) {
        assertSame(409, $create('employee', "2027-05-$from", "2027-05-$to"));
    }

    assertSame(201, $create('employee', '2027-05-03', '2027-05-03'));
    assertSame(201, $create('employee', '2027-05-07', '2027-05-07'));
    assertSame(201, $create('other', '2027-05-04', '2027-05-06'));

    $send('PUT', '/api/v1/leave-requests/1/approve', token: $token['manager']);
    assertSame(409, $create('employee', '2027-05-04', '2027-05-06'));
});

test('leave requests: rejected and cancelled requests free their dates', function (): void {
    [$send, , $token] = leaveApi();

    foreach (['reject' => 'manager', 'cancel' => 'employee'] as $action => $who) {
        $id = $send('POST', '/api/v1/leave-requests', leaveBody(), $token['employee'])->body['data']['id'];
        assertSame(200, $send('PUT', "/api/v1/leave-requests/$id/$action", token: $token[$who])->status);
    }

    assertSame(201, $send('POST', '/api/v1/leave-requests', leaveBody(), $token['employee'])->status);
});

test('leave requests: each role sees only what it may', function (): void {
    [$send, , $token] = leaveApi();
    foreach (['admin', 'manager', 'employee', 'other', 'hrmanager'] as $who) {
        $send('POST', '/api/v1/leave-requests', leaveBody(), $token[$who]);
    }

    // Requests 1 to 5 are by users 1 to 5. Admin, manager and employee are in IT.
    $visible = ['admin' => [1, 2, 3, 4, 5], 'manager' => [1, 2, 3], 'employee' => [3], 'other' => [4], 'hrmanager' => [4, 5]];

    foreach ($visible as $who => $ids) {
        $list = $send('GET', '/api/v1/leave-requests', token: $token[$who])->body['data'];
        assertSame([$who, $ids], [$who, array_column($list, 'id')]);

        foreach (range(1, 5) as $id) {
            $expected = in_array($id, $ids, true) ? 200 : 403;
            assertSame([$who, $id, $expected], [$who, $id, $send('GET', "/api/v1/leave-requests/$id", token: $token[$who])->status]);
        }
    }

    // Only an ADMIN learns that a request does not exist.
    assertSame(404, $send('GET', '/api/v1/leave-requests/99', token: $token['admin'])->status);
    assertSame(403, $send('GET', '/api/v1/leave-requests/99', token: $token['employee'])->status);
    assertSame(401, $send('GET', '/api/v1/leave-requests')->status);
});

test('leave requests: a manager approves and rejects for their department, an ADMIN for any', function (): void {
    [$send, , $token] = leaveApi();
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['employee']);
    $send('POST', '/api/v1/leave-requests', leaveBody(['startDate' => '2027-06-01', 'endDate' => '2027-06-01']), $token['employee']);
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['other']);

    $approved = $send('PUT', '/api/v1/leave-requests/1/approve', token: $token['manager']);
    assertSame([200, 'APPROVED', 2], [$approved->status, $approved->body['data']['status'], $approved->body['data']['approveBy']]);
    assertSame($approved->body['data']['approveAt'], (new DateTimeImmutable($approved->body['data']['approveAt']))->format(DATE_ATOM));

    $rejected = $send('PUT', '/api/v1/leave-requests/2/reject', token: $token['manager']);
    assertSame([200, 'REJECTED', 2], [$rejected->status, $rejected->body['data']['status'], $rejected->body['data']['approveBy']]);

    $byAdmin = $send('PUT', '/api/v1/leave-requests/3/approve', token: $token['admin']);
    assertSame([200, 1], [$byAdmin->status, $byAdmin->body['data']['approveBy']]);
});

test('leave requests: no deciding outside the department, as an employee, or for oneself', function (): void {
    [$send, $repositories, $token] = leaveApi();
    foreach (['employee', 'manager', 'admin'] as $who) {
        $send('POST', '/api/v1/leave-requests', leaveBody(), $token[$who]);
    }
    $before = $repositories->leaveRequests()->findAll();

    $refused = [
        ['employee', 1], // own
        ['employee', 2],
        ['other', 1],
        ['hrmanager', 1], // another department
        ['manager', 2], // own
        ['admin', 3], // own
        ['manager', 99],
    ];
    foreach ($refused as [$who, $id]) {
        foreach (['approve', 'reject'] as $action) {
            $response = $send('PUT', "/api/v1/leave-requests/$id/$action", token: $token[$who]);
            assertSame([$who, $id, 403], [$who, $id, $response->status]);
        }
    }

    assertSame(404, $send('PUT', '/api/v1/leave-requests/99/approve', token: $token['admin'])->status);
    assertSame($before, $repositories->leaveRequests()->findAll());
});

test('leave requests: the service refuses an employee without the route middleware', function (): void {
    [$send, $repositories, $token] = leaveApi();
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['other']);
    $service = new LeaveRequestService(
        $repositories->leaveRequests(), $repositories->users(), $repositories->departments(),
        $repositories->leaveTypes(), $repositories->holidays(), $repositories->integrityLock(),
    );

    assertThrows(AuthorizationException::class, fn () => $service->approve(new AuthenticatedUser(3, 'EMPLOYEE', 0), 1));
});

test('leave requests: only the requester cancels, and only while pending', function (): void {
    [$send, , $token] = leaveApi();
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['employee']);

    foreach (['admin', 'manager', 'other', 'hrmanager'] as $who) {
        assertSame([$who, 403], [$who, $send('PUT', '/api/v1/leave-requests/1/cancel', token: $token[$who])->status]);
    }

    $cancelled = $send('PUT', '/api/v1/leave-requests/1/cancel', token: $token['employee']);
    assertSame([200, 'CANCELLED', null, null], [
        $cancelled->status, $cancelled->body['data']['status'], $cancelled->body['data']['approveBy'], $cancelled->body['data']['approveAt'],
    ]);
    assertSame(404, $send('PUT', '/api/v1/leave-requests/99/cancel', token: $token['admin'])->status);
});

test('leave requests: a status change is a PUT, not a POST', function (): void {
    [$send, , $token] = leaveApi();
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['employee']);

    foreach (['approve', 'reject', 'cancel'] as $action) {
        assertSame([$action, 405], [$action, $send('POST', "/api/v1/leave-requests/1/$action", token: $token['admin'])->status]);
    }
});

test('leave requests: a final status never changes', function (): void {
    [$send, $repositories, $token] = leaveApi();
    // Three working days.
    foreach (['2027-05-03', '2027-06-01', '2027-07-01'] as $date) {
        assertSame(201, $send('POST', '/api/v1/leave-requests', leaveBody(['startDate' => $date, 'endDate' => $date]), $token['employee'])->status);
    }
    $send('PUT', '/api/v1/leave-requests/1/approve', token: $token['manager']);
    $send('PUT', '/api/v1/leave-requests/2/reject', token: $token['manager']);
    $send('PUT', '/api/v1/leave-requests/3/cancel', token: $token['employee']);
    $before = $repositories->leaveRequests()->findAll();

    foreach ([1, 2, 3] as $id) {
        foreach (['approve' => 'manager', 'reject' => 'admin', 'cancel' => 'employee'] as $action => $who) {
            $response = $send('PUT', "/api/v1/leave-requests/$id/$action", token: $token[$who]);
            assertSame([$id, $action, 409], [$id, $action, $response->status]);
        }
    }

    assertSame($before, $repositories->leaveRequests()->findAll());
});

test('leave requests: the leave type and users they refer to cannot be deleted', function (): void {
    [$send, , $token] = leaveApi();
    $send('POST', '/api/v1/leave-requests', leaveBody(), $token['other']);
    $send('PUT', '/api/v1/leave-requests/1/approve', token: $token['admin']);

    assertSame(409, $send('DELETE', '/api/v1/leave-types/1', token: $token['admin'])->status);
    assertSame(409, $send('DELETE', '/api/v1/users/4', token: $token['admin'])->status); // requester
    assertSame(204, $send('DELETE', '/api/v1/users/3', token: $token['admin'])->status); // no requests

    // A second administrator, so that the approver is not the last one.
    $send('POST', '/api/v1/users', userBody(['roleId' => 1]), $token['admin']);
    $second = $send('POST', '/api/v1/auth/login', ['email' => 'dara@example.com', 'password' => 'secret-password1'])->body['data']['token'];
    $delete = $send('DELETE', '/api/v1/users/1', token: $second);
    assertSame([409, 'This user has leave requests. Set their status to TERMINATED instead.'], [$delete->status, $delete->body['error']['message']]);
});

/** Storage with user 1 in department 1 and leave type 1, for the race tests. */
function leaveRaceFolder(): array
{
    $folder = freshDatabase();
    $repositories = repositories();
    seedRoles($repositories);
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
    $repositories->positions()->create(['name' => 'Developer', 'description' => null, 'departmentId' => 1]);
    $repositories->users()->create(userFixture(['name' => 'A', 'email' => 'a@example.com', 'roleId' => 3, 'departmentId' => 1, 'status' => 'ACTIVE']));
    $repositories->leaveTypes()->create(leaveTypeFixture(['name' => 'Annual']));

    return [$folder, $repositories];
}

test('race: a second overlapping request is refused', function (): void {
    [$folder, $repositories] = leaveRaceFolder();

    assertSame(['request-leave:ok', 'request-leave:ConflictException'], race($folder, 'request-leave', 'request-leave'));
    assertSame(1, count($repositories->leaveRequests()->findAll()));
});

test('race: a leave type cannot be deleted while a request for it is made', function (): void {
    [$folder] = leaveRaceFolder();
    assertSame(['request-leave:ok', 'delete-leave-type:ConflictException'], race($folder, 'request-leave', 'delete-leave-type'));

    [$folder, $repositories] = leaveRaceFolder();
    assertSame(['delete-leave-type:ok', 'request-leave:ValidationException'], race($folder, 'delete-leave-type', 'request-leave'));
    assertSame([], $repositories->leaveRequests()->findAll());
});

test('race: a user cannot be deleted while requesting leave', function (): void {
    [$folder, $repositories] = leaveRaceFolder();

    assertSame(['request-leave:ok', 'delete-user:ConflictException'], race($folder, 'request-leave', 'delete-user'));
    assertSame(1, count($repositories->users()->findAll()));
});

test('race: of an approval, a rejection and a cancellation only the first counts', function (): void {
    foreach ([['approve-leave', 'reject-leave', 'APPROVED'], ['cancel-leave', 'approve-leave', 'CANCELLED']] as [$first, $second, $status]) {
        [$folder, $repositories] = leaveRaceFolder();
        $repositories->users()->create(userFixture(['roleId' => 1])); // user 2 decides
        $repositories->leaveRequests()->create(leaveRequestFixture(['userId' => 1, 'leaveTypeId' => 1, 'status' => 'PENDING']));

        assertSame(["$first:ok", "$second:ConflictException"], race($folder, $first, $second));
        assertSame($status, $repositories->leaveRequests()->findById(1)['status']);
    }
});

test('leave requests: concurrent overlapping requests: exactly one wins', function (): void {
    [$folder, $repositories] = leaveRaceFolder();

    $printed = writeConcurrently($folder, 'leave-request', 6, 5);

    assertSame([5, 25], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(5, count($repositories->leaveRequests()->findAll()));
});
