<?php

declare(strict_types=1);

/** @return array<string, mixed> */
function leaveTypeBody(array $changes = []): array
{
    return $changes + ['name' => 'Annual Leave', 'isPaid' => true, 'requiresApproval' => true];
}

test('leave types: create, list and get', function (): void {
    [$send] = api();
    assertSame([], $send('GET', '/api/v1/leave-types')->body['data']);

    $created = $send('POST', '/api/v1/leave-types', leaveTypeBody([
        'name' => ' Unpaid Leave ', 'isPaid' => false, 'requiresApproval' => false, 'description' => ' No salary ',
    ]));
    assertSame(201, $created->status);
    $record = $created->body['data'];
    assertSame(['id', 'name', 'description', 'isPaid', 'requiresApproval', 'createdAt', 'updatedAt'], array_keys($record));
    assertSame([1, 'Unpaid Leave', 'No salary', false, false], array_slice(array_values($record), 0, 5));
    assertSame($record['createdAt'], $record['updatedAt']);

    // Booleans stay booleans after a round trip through storage.
    assertSame([$record], $send('GET', '/api/v1/leave-types')->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/leave-types/1')->body);
});

test('leave types: replace keeps createdAt, renews updatedAt and resets the description', function (): void {
    [$send, $repositories] = api();
    $send('POST', '/api/v1/leave-types', leaveTypeBody(['description' => 'Old']));
    $old = '2000-01-01T00:00:00+07:00';
    $repositories->leaveTypes()->update(1, ['createdAt' => $old, 'updatedAt' => $old]);

    $response = $send('PUT', '/api/v1/leave-types/1', leaveTypeBody(['name' => 'Vacation', 'isPaid' => false]));
    assertSame(200, $response->status);
    $record = $response->body['data'];
    assertSame([1, 'Vacation', null, false, true, $old], array_slice(array_values($record), 0, 6));
    assertSame(true, $record['updatedAt'] > $old);
});

test('leave types: names are unique ignoring letter case, but a type may keep its own', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/leave-types', leaveTypeBody());
    $send('POST', '/api/v1/leave-types', leaveTypeBody(['name' => 'Sick Leave']));
    $before = $send('GET', '/api/v1/leave-types')->body['data'];

    $duplicates = [
        $send('POST', '/api/v1/leave-types', leaveTypeBody(['name' => '  ANNUAL leave '])),
        $send('PUT', '/api/v1/leave-types/2', leaveTypeBody(['name' => 'annual LEAVE'])),
    ];

    foreach ($duplicates as $response) {
        assertSame(409, $response->status);
        assertSame(['name' => 'This value is already in use.'], $response->body['error']['fields']);
    }

    assertSame($before, $send('GET', '/api/v1/leave-types')->body['data']);
    assertSame(200, $send('PUT', '/api/v1/leave-types/1', leaveTypeBody(['name' => 'ANNUAL LEAVE']))->status);
});

test('leave types: delete, and missing or malformed ids are 404', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/leave-types', leaveTypeBody());

    assertSame(204, $send('DELETE', '/api/v1/leave-types/1')->status);

    foreach (['1', '999', '0', 'abc'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $send($method, "/api/v1/leave-types/$id");
            assertSame([404, 'Leave type not found.'], [$response->status, $response->body['error']['message']]);
        }
    }
});

test('leave types: invalid input is 422 on create and replace, and nothing changes', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/leave-types', leaveTypeBody());
    $before = $send('GET', '/api/v1/leave-types')->body['data'];

    $cases = [
        [[], ['name', 'isPaid', 'requiresApproval']],
        [leaveTypeBody(['name' => '  ']), ['name']],
        [leaveTypeBody(['name' => str_repeat('a', 101)]), ['name']],
        [leaveTypeBody(['name' => 7]), ['name']],
        [leaveTypeBody(['description' => str_repeat('a', 501)]), ['description']],
    ];
    foreach (['true', 'false', 1, 0, 'yes', '', null, [true]] as $value) {
        $cases[] = [leaveTypeBody(['isPaid' => $value]), ['isPaid']];
        $cases[] = [leaveTypeBody(['requiresApproval' => $value]), ['requiresApproval']];
    }

    foreach ($cases as [$body, $fields]) {
        foreach ([['POST', '/api/v1/leave-types'], ['PUT', '/api/v1/leave-types/1']] as [$method, $path]) {
            $response = $send($method, $path, $body);
            assertSame([422, 'Validation failed.'], [$response->status, $response->body['error']['message']]);
            assertSame($fields, array_keys($response->body['error']['fields']));
        }
    }

    assertSame($before, $send('GET', '/api/v1/leave-types')->body['data']);
});

test('leave types: every role can read, only an ADMIN can write', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');
    assertSame(201, $send('POST', '/api/v1/leave-types', leaveTypeBody(), $admin)->status);
    assertSame(200, $send('GET', '/api/v1/leave-types', token: $admin)->status);
    assertSame(200, $send('GET', '/api/v1/leave-types/1', token: $admin)->status);
    assertSame(200, $send('PUT', '/api/v1/leave-types/1', leaveTypeBody(['name' => 'Vacation']), $admin)->status);

    foreach (['manager', 'employee'] as $who) {
        $token = login($send, $who);
        assertSame(200, $send('GET', '/api/v1/leave-types', token: $token)->status);
        assertSame(200, $send('GET', '/api/v1/leave-types/1', token: $token)->status);
        assertSame(403, $send('POST', '/api/v1/leave-types', leaveTypeBody(['name' => 'Other']), $token)->status);
        assertSame(403, $send('PUT', '/api/v1/leave-types/1', leaveTypeBody(), $token)->status);
        assertSame(403, $send('DELETE', '/api/v1/leave-types/1', token: $token)->status);
    }

    $records = $send('GET', '/api/v1/leave-types', token: $admin)->body['data'];
    assertSame([1, 'Vacation'], [count($records), $records[0]['name']]);
    assertSame(204, $send('DELETE', '/api/v1/leave-types/1', token: $admin)->status);
});

test('leave types: concurrent creates of the same name in any case: exactly one wins', function (): void {
    $folder = tempStorage();
    mkdir($folder, 0775, true);
    $printed = writeConcurrently($folder, 'leave-type', 6, 5);

    assertSame([5, 25], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(5, count((new App\Modules\Repositories($folder))->leaveTypes()->findAll()));
});
