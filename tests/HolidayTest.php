<?php

declare(strict_types=1);

/** @return array<string, mixed> */
function holidayBody(array $changes = []): array
{
    return $changes + ['name' => 'Khmer New Year', 'date' => '2027-04-14'];
}

test('holidays: create, list and get', function (): void {
    [$send] = api();
    assertSame([], $send('GET', '/api/v1/holidays')->body['data']);

    $created = $send('POST', '/api/v1/holidays', ['name' => ' Khmer New Year ', 'date' => " 2027-04-14\n", 'description' => ' ចូលឆ្នាំខ្មែរ ']);
    assertSame(201, $created->status);
    $record = $created->body['data'];
    assertSame(['id', 'name', 'date', 'description', 'createdAt', 'updatedAt'], array_keys($record));
    assertSame([1, 'Khmer New Year', '2027-04-14', 'ចូលឆ្នាំខ្មែរ'], array_slice(array_values($record), 0, 4));
    assertSame($record['createdAt'], $record['updatedAt']);
    assertSame($record['createdAt'], (new DateTimeImmutable($record['createdAt']))->format(DATE_ATOM));

    assertSame([$record], $send('GET', '/api/v1/holidays')->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/holidays/1')->body);
});

test('holidays: past and future dates are allowed, a blank description is null', function (): void {
    [$send] = api();

    foreach (['1999-01-01', '2028-02-29', '2099-12-31'] as $date) {
        $response = $send('POST', '/api/v1/holidays', holidayBody(['date' => $date, 'description' => '  ']));
        assertSame(201, $response->status);
        assertSame(null, $response->body['data']['description']);
    }
});

test('holidays: unknown fields, including id and createdAt, are ignored', function (): void {
    [$send] = api();
    $record = $send('POST', '/api/v1/holidays', holidayBody(['id' => 50, 'createdAt' => 'x', 'extra' => 1]))->body['data'];

    assertSame(1, $record['id']);
    assertSame(false, $record['createdAt'] === 'x' || isset($record['extra']));
});

test('holidays: replace keeps createdAt, renews updatedAt and resets the description', function (): void {
    [$send, $repositories] = api();
    $send('POST', '/api/v1/holidays', holidayBody(['description' => 'Old']));
    $old = '2000-01-01T00:00:00+07:00';
    $repositories->holidays()->update(1, ['createdAt' => $old, 'updatedAt' => $old]);

    $response = $send('PUT', '/api/v1/holidays/1', holidayBody(['name' => 'New Year', 'date' => '2027-04-15', 'createdAt' => 'x']));
    assertSame(200, $response->status);
    $record = $response->body['data'];
    assertSame([1, 'New Year', '2027-04-15', null, $old], array_slice(array_values($record), 0, 5));
    assertSame(true, $record['updatedAt'] > $old);
    assertSame($record, $send('GET', '/api/v1/holidays/1')->body['data']);
});

test('holidays: a date can be used only once, but a holiday may keep its own', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holidays', holidayBody());
    $send('POST', '/api/v1/holidays', holidayBody(['date' => '2027-05-01']));
    $before = $send('GET', '/api/v1/holidays')->body['data'];

    $duplicates = [
        $send('POST', '/api/v1/holidays', holidayBody(['name' => 'Other'])),
        $send('PUT', '/api/v1/holidays/2', holidayBody()),
    ];

    foreach ($duplicates as $response) {
        assertSame(409, $response->status);
        assertSame(['date' => 'This value is already in use.'], $response->body['error']['fields']);
    }

    assertSame($before, $send('GET', '/api/v1/holidays')->body['data']);
    assertSame(200, $send('PUT', '/api/v1/holidays/1', holidayBody(['name' => 'Renamed']))->status);
});

test('holidays: delete, then the date is free again', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holidays', holidayBody());

    assertSame(204, $send('DELETE', '/api/v1/holidays/1')->status);
    assertSame(404, $send('GET', '/api/v1/holidays/1')->status);
    assertSame(404, $send('DELETE', '/api/v1/holidays/1')->status);
    // Ids are not reused.
    assertSame(2, $send('POST', '/api/v1/holidays', holidayBody())->body['data']['id']);
});

test('holidays: missing or malformed ids are 404', function (): void {
    [$send] = api();

    foreach (['999', '0', 'abc'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $send($method, "/api/v1/holidays/$id");
            assertSame([404, 'Holiday not found.'], [$response->status, $response->body['error']['message']]);
        }
    }
});

test('holidays: invalid input is 422 on create and replace, and nothing changes', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/holidays', holidayBody());
    $before = $send('GET', '/api/v1/holidays')->body['data'];

    $cases = [
        [[], ['name', 'date']],
        [['name' => '  ', 'date' => '2027-05-01'], ['name']],
        [['name' => str_repeat('a', 101), 'date' => '2027-05-01'], ['name']],
        [['name' => 5, 'date' => '2027-05-01'], ['name']],
        [['name' => ['A'], 'date' => '2027-05-01'], ['name']],
        [['name' => 'A', 'date' => '2027-05-01', 'description' => str_repeat('a', 501)], ['description']],
        [['name' => 'A', 'date' => '2027-05-01', 'description' => true], ['description']],
    ];
    // Wrong formats, then dates that are not in the calendar.
    foreach (['01-05-2027', '2027/05/01', '2027-5-1', 'tomorrow', '2027-05-01T00:00:00', 20270501, '2027-02-30', '2027-02-29', '2027-13-01', '2027-04-31', '2027-00-10'] as $date) {
        $cases[] = [['name' => 'A', 'date' => $date], ['date']];
    }

    foreach ($cases as [$body, $fields]) {
        foreach ([['POST', '/api/v1/holidays'], ['PUT', '/api/v1/holidays/1']] as [$method, $path]) {
            $response = $send($method, $path, $body);
            assertSame([422, 'Validation failed.'], [$response->status, $response->body['error']['message']]);
            assertSame($fields, array_keys($response->body['error']['fields']));
        }
    }

    assertSame($before, $send('GET', '/api/v1/holidays')->body['data']);
});

test('holidays: every role can read, only an ADMIN can write', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');
    assertSame(201, $send('POST', '/api/v1/holidays', holidayBody(), $admin)->status);
    assertSame(200, $send('GET', '/api/v1/holidays', token: $admin)->status);
    assertSame(200, $send('GET', '/api/v1/holidays/1', token: $admin)->status);
    assertSame(200, $send('PUT', '/api/v1/holidays/1', holidayBody(['name' => 'Renamed']), $admin)->status);

    foreach (['manager', 'employee'] as $who) {
        $token = login($send, $who);
        assertSame(200, $send('GET', '/api/v1/holidays', token: $token)->status);
        assertSame(200, $send('GET', '/api/v1/holidays/1', token: $token)->status);
        assertSame(403, $send('POST', '/api/v1/holidays', holidayBody(['date' => '2027-06-01']), $token)->status);
        assertSame(403, $send('PUT', '/api/v1/holidays/1', holidayBody(), $token)->status);
        assertSame(403, $send('DELETE', '/api/v1/holidays/1', token: $token)->status);
    }

    $records = $send('GET', '/api/v1/holidays', token: $admin)->body['data'];
    assertSame([1, 'Renamed'], [count($records), $records[0]['name']]);
    assertSame(204, $send('DELETE', '/api/v1/holidays/1', token: $admin)->status);
});

test('holidays: concurrent creates of the same date: exactly one wins', function (): void {
    $folder = tempStorage();
    mkdir($folder, 0775, true);
    $printed = writeConcurrently($folder, 'holiday', 6, 5);

    assertSame([5, 25], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(5, count((new App\Modules\Repositories($folder))->holidays()->findAll()));
});

test('holidays: concurrent moves to the same date: exactly one wins', function (): void {
    $folder = tempStorage();
    $holidays = (new App\Modules\Repositories($folder))->holidays();
    for ($i = 1; $i <= 6; $i++) {
        $holidays->create(['name' => "H$i", 'date' => "2027-01-0$i", 'description' => null]);
    }

    $printed = writeConcurrently($folder, 'holiday-move', 6, 1);

    assertSame([1, 5], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(1, count(array_filter($holidays->findAll(), static fn (array $h): bool => $h['date'] === '2027-12-31')));
});
