<?php

declare(strict_types=1);

/** @return array<string, mixed> */
function holidayGroupBody(array $changes = []): array
{
    return $changes + ['name' => 'Public Holidays 2027', 'year' => 2027];
}

test('holiday groups: create, list, get, replace and delete', function (): void {
    [$send] = api();
    assertSame([], $send('GET', '/api/v1/holiday-groups')->body['data']);

    $created = $send('POST', '/api/v1/holiday-groups', holidayGroupBody(['name' => ' Public Holidays 2027 ', 'description' => ' Cambodia ', 'id' => 9]));
    assertSame(201, $created->status);
    $record = ['id' => 1, 'name' => 'Public Holidays 2027', 'year' => 2027, 'description' => 'Cambodia'];
    assertSame(['data' => $record], $created->body);
    assertSame([$record], $send('GET', '/api/v1/holiday-groups')->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/holiday-groups/1')->body);

    $replaced = $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(['name' => 'Company', 'year' => 2028]));
    assertSame(200, $replaced->status);
    assertSame(['id' => 1, 'name' => 'Company', 'year' => 2028, 'description' => null], $replaced->body['data']);

    assertSame(204, $send('DELETE', '/api/v1/holiday-groups/1')->status);
    assertSame(404, $send('GET', '/api/v1/holiday-groups/1')->status);
});

test('holiday groups: missing or malformed ids are 404', function (): void {
    [$send] = api();

    foreach (['999', '0', 'abc'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $send($method, "/api/v1/holiday-groups/$id");
            assertSame([404, 'Holiday group not found.'], [$response->status, $response->body['error']['message']]);
        }
    }
});

test('holiday groups: invalid input is 422 and nothing changes', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holiday-groups', holidayGroupBody());
    $before = $send('GET', '/api/v1/holiday-groups')->body['data'];

    $cases = [
        [[], ['name', 'year']],
        [holidayGroupBody(['name' => '  ']), ['name']],
        [holidayGroupBody(['name' => str_repeat('a', 101)]), ['name']],
        [holidayGroupBody(['description' => str_repeat('a', 501)]), ['description']],
    ];
    foreach (['2027', 2027.5, 999, 10000, -2027, true, null] as $year) {
        $cases[] = [holidayGroupBody(['year' => $year]), ['year']];
    }

    foreach ($cases as [$body, $fields]) {
        foreach ([['POST', '/api/v1/holiday-groups'], ['PUT', '/api/v1/holiday-groups/1']] as [$method, $path]) {
            $response = $send($method, $path, $body);
            assertSame(422, $response->status);
            assertSame($fields, array_keys($response->body['error']['fields']));
        }
    }

    assertSame($before, $send('GET', '/api/v1/holiday-groups')->body['data']);
});

test('holiday groups: a name is unique within a year, ignoring letter case', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holiday-groups', holidayGroupBody(['name' => 'Public']));
    assertSame(201, $send('POST', '/api/v1/holiday-groups', holidayGroupBody(['name' => 'Public', 'year' => 2028]))->status);

    foreach ([
        $send('POST', '/api/v1/holiday-groups', holidayGroupBody(['name' => ' PUBLIC '])),
        $send('PUT', '/api/v1/holiday-groups/2', holidayGroupBody(['name' => 'public'])),
    ] as $response) {
        assertSame(409, $response->status);
        assertSame(['name', 'year'], array_keys($response->body['error']['fields']));
    }

    assertSame(200, $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(['name' => 'PUBLIC']))->status);
});

test('holiday groups: holidays block deleting and changing the year', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holiday-groups', holidayGroupBody());
    $send('POST', '/api/v1/holidays', holidayBody());

    $delete = $send('DELETE', '/api/v1/holiday-groups/1');
    assertSame([409, 'This holiday group still has holidays.'], [$delete->status, $delete->body['error']['message']]);
    assertSame(409, $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(['year' => 2028]))->status);
    assertSame(200, $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(['name' => 'Renamed']))->status);

    assertSame(204, $send('DELETE', '/api/v1/holidays/1')->status);
    assertSame(204, $send('DELETE', '/api/v1/holiday-groups/1')->status);
});

test('holiday groups: every role can read, only an ADMIN can write', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');
    assertSame(201, $send('POST', '/api/v1/holiday-groups', holidayGroupBody(), $admin)->status);
    assertSame(200, $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(['name' => 'Renamed']), $admin)->status);

    foreach (['admin', 'manager', 'employee'] as $who) {
        $token = login($send, $who);
        assertSame(200, $send('GET', '/api/v1/holiday-groups', token: $token)->status);
        assertSame(200, $send('GET', '/api/v1/holiday-groups/1', token: $token)->status);
    }

    foreach (['manager', 'employee'] as $who) {
        $token = login($send, $who);
        assertSame(403, $send('POST', '/api/v1/holiday-groups', holidayGroupBody(['name' => 'Other']), $token)->status);
        assertSame(403, $send('PUT', '/api/v1/holiday-groups/1', holidayGroupBody(), $token)->status);
        assertSame(403, $send('DELETE', '/api/v1/holiday-groups/1', token: $token)->status);
    }

    assertSame(401, $send('GET', '/api/v1/holiday-groups')->status);
    assertSame(204, $send('DELETE', '/api/v1/holiday-groups/1', token: $admin)->status);
});

/** A storage folder with group 1 for 2027, for the race tests. */
function holidayRaceFolder(): array
{
    $folder = tempStorage();
    $repositories = new App\Modules\Repositories($folder);
    $repositories->holidayGroups()->create(['name' => 'Public', 'year' => 2027, 'description' => null]);

    return [$folder, $repositories];
}

test('race: a group delete during a holiday create is refused', function (): void {
    [$folder, $repositories] = holidayRaceFolder();

    assertSame(['create-holiday:ok', 'delete-holiday-group:ConflictException'], race($folder, 'create-holiday', 'delete-holiday-group'));
    assertSame(1, count($repositories->holidayGroups()->findAll()));
});

test('race: a holiday created during a group delete is refused', function (): void {
    [$folder, $repositories] = holidayRaceFolder();

    assertSame(['delete-holiday-group:ok', 'create-holiday:ValidationException'], race($folder, 'delete-holiday-group', 'create-holiday'));
    assertSame([], $repositories->holidays()->findAll());
});

test('race: a holiday created during a year change is refused', function (): void {
    [$folder, $repositories] = holidayRaceFolder();

    assertSame(['change-group-year:ok', 'create-holiday:ValidationException'], race($folder, 'change-group-year', 'create-holiday'));
    assertSame([], $repositories->holidays()->findAll());
});
