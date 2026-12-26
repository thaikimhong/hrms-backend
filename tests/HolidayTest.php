<?php

declare(strict_types=1);

use App\Core\Storage\JsonRepository;
use App\Modules\Holiday\HolidayMigrator;
use App\Modules\Repositories;

/** api() with holiday groups 1 (2027) and 2 (2028). */
function holidayApi(): array
{
    [$send, $repositories] = api();
    $send('POST', '/api/v1/holiday-groups', ['name' => 'Public', 'year' => 2027]);
    $send('POST', '/api/v1/holiday-groups', ['name' => 'Public', 'year' => 2028]);

    return [$send, $repositories];
}

test('holidays: create a multi-day holiday, list and get', function (): void {
    [$send] = holidayApi();
    assertSame([], $send('GET', '/api/v1/holidays')->body['data']);

    $created = $send('POST', '/api/v1/holidays', holidayBody(['name' => ' Khmer New Year ', 'fromDate' => " 2027-04-14\n", 'description' => ' ចូលឆ្នាំខ្មែរ ']));
    assertSame(201, $created->status);
    $record = $created->body['data'];
    assertSame(['id', 'holidayGroupId', 'name', 'fromDate', 'toDate', 'numberOfDays', 'description', 'createdAt', 'updatedAt'], array_keys($record));
    assertSame([1, 1, 'Khmer New Year', '2027-04-14', '2027-04-16', 3, 'ចូលឆ្នាំខ្មែរ'], array_slice(array_values($record), 0, 7));
    assertSame($record['createdAt'], $record['updatedAt']);

    assertSame([$record], $send('GET', '/api/v1/holidays')->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/holidays/1')->body);
});

test('holidays: numberOfDays counts calendar days and ignores the client', function (): void {
    [$send] = holidayApi();
    $cases = [
        ['2027-01-01', '2027-01-01', 1, 1],
        ['2027-02-27', '2027-03-01', 3, 1],
        ['2027-05-01', '2027-05-03', 3, 1], // Saturday to Monday: the weekend counts
        ['2027-12-31', '2028-01-02', 3, 1], // may end in the next year
        ['2028-02-28', '2028-03-01', 3, 2], // leap year
    ];

    foreach ($cases as [$from, $to, $days, $group]) {
        $response = $send('POST', '/api/v1/holidays', holidayBody(['holidayGroupId' => $group, 'fromDate' => $from, 'toDate' => $to, 'numberOfDays' => 99]));
        assertSame([201, $days], [$response->status, $response->body['data']['numberOfDays']]);
    }
});

test('holidays: replace changes dates and group, keeps createdAt and resets the description', function (): void {
    [$send, $repositories] = holidayApi();
    $send('POST', '/api/v1/holidays', holidayBody(['description' => 'Old']));
    $old = '2000-01-01T00:00:00+07:00';
    $repositories->holidays()->update(1, ['createdAt' => $old, 'updatedAt' => $old]);

    $response = $send('PUT', '/api/v1/holidays/1', holidayBody(['holidayGroupId' => 2, 'name' => 'New Year', 'fromDate' => '2028-04-13', 'toDate' => '2028-04-16', 'numberOfDays' => 1]));
    assertSame(200, $response->status);
    $record = $response->body['data'];
    assertSame([1, 2, 'New Year', '2028-04-13', '2028-04-16', 4, null, $old], array_slice(array_values($record), 0, 8));
    assertSame(true, $record['updatedAt'] > $old);
    assertSame($record, $send('GET', '/api/v1/holidays/1')->body['data']);
});

test('holidays: ranges cannot share a day, in any group', function (): void {
    [$send] = holidayApi();
    $send('POST', '/api/v1/holidays', holidayBody()); // 14 to 16
    $send('POST', '/api/v1/holiday-groups', ['name' => 'Company', 'year' => 2027]);

    $overlaps = [
        ['2027-04-14', '2027-04-16'], // same
        ['2027-04-12', '2027-04-14'], // touches the first day
        ['2027-04-16', '2027-04-18'], // touches the last day
        ['2027-04-15', '2027-04-15'], // inside
        ['2027-04-01', '2027-04-30'], // around
    ];

    foreach ($overlaps as [$from, $to]) {
        foreach ([1, 3] as $group) {
            $response = $send('POST', '/api/v1/holidays', holidayBody(['holidayGroupId' => $group, 'fromDate' => $from, 'toDate' => $to]));
            assertSame([409, 'These dates overlap the holiday with id 1.'], [$response->status, $response->body['error']['message']]);
        }
    }

    // The days on either side are free.
    assertSame(201, $send('POST', '/api/v1/holidays', holidayBody(['fromDate' => '2027-04-13', 'toDate' => '2027-04-13']))->status);
    assertSame(201, $send('POST', '/api/v1/holidays', holidayBody(['fromDate' => '2027-04-17', 'toDate' => '2027-04-17']))->status);

    // A holiday may overlap its own old dates, but not another's.
    assertSame(200, $send('PUT', '/api/v1/holidays/1', holidayBody(['fromDate' => '2027-04-15']))->status);
    assertSame(409, $send('PUT', '/api/v1/holidays/1', holidayBody(['fromDate' => '2027-04-13']))->status);
    assertSame('2027-04-15', $send('GET', '/api/v1/holidays/1')->body['data']['fromDate']);
});

test('holidays: delete, then the dates are free again', function (): void {
    [$send] = holidayApi();
    $send('POST', '/api/v1/holidays', holidayBody());

    assertSame(204, $send('DELETE', '/api/v1/holidays/1')->status);
    assertSame(404, $send('GET', '/api/v1/holidays/1')->status);
    assertSame(404, $send('DELETE', '/api/v1/holidays/1')->status);
    assertSame(2, $send('POST', '/api/v1/holidays', holidayBody())->body['data']['id']);
});

test('holidays: missing or malformed ids are 404', function (): void {
    [$send] = holidayApi();

    foreach (['999', '0', 'abc'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $send($method, "/api/v1/holidays/$id");
            assertSame([404, 'Holiday not found.'], [$response->status, $response->body['error']['message']]);
        }
    }
});

test('holidays: invalid input is 422 on create and replace, and nothing changes', function (): void {
    [$send] = holidayApi();
    $send('POST', '/api/v1/holidays', holidayBody());
    $before = $send('GET', '/api/v1/holidays')->body['data'];

    $cases = [
        [[], ['holidayGroupId', 'name', 'fromDate', 'toDate']],
        [holidayBody(['name' => '  ']), ['name']],
        [holidayBody(['name' => str_repeat('a', 101)]), ['name']],
        [holidayBody(['description' => str_repeat('a', 501)]), ['description']],
        [holidayBody(['holidayGroupId' => '1']), ['holidayGroupId']],
        [holidayBody(['holidayGroupId' => 99]), ['holidayGroupId']],
        [holidayBody(['fromDate' => '2027-04-17']), ['toDate']], // after toDate
        [holidayBody(['holidayGroupId' => 2]), ['fromDate']], // group of another year
        // The old Phase 11 shape.
        [['name' => 'A', 'date' => '2027-05-01'], ['holidayGroupId', 'fromDate', 'toDate']],
    ];
    foreach (['01-05-2027', '2027/05/01', '2027-5-1', 'tomorrow', '2027-05-01T00:00:00', 20270501, '2027-02-30', '2027-02-29', '2027-13-01', '2027-04-31'] as $date) {
        $cases[] = [holidayBody(['fromDate' => $date]), ['fromDate']];
        $cases[] = [holidayBody(['toDate' => $date]), ['toDate']];
    }

    foreach ($cases as [$body, $fields]) {
        foreach ([['POST', '/api/v1/holidays'], ['PUT', '/api/v1/holidays/1']] as [$method, $path]) {
            $response = $send($method, $path, $body);
            assertSame(422, $response->status);
            assertSame($fields, array_keys($response->body['error']['fields']));
        }
    }

    assertSame($before, $send('GET', '/api/v1/holidays')->body['data']);
});

test('holidays: every role can read, only an ADMIN can write', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');
    $send('POST', '/api/v1/holiday-groups', ['name' => 'Public', 'year' => 2027], $admin);
    assertSame(201, $send('POST', '/api/v1/holidays', holidayBody(), $admin)->status);
    assertSame(200, $send('GET', '/api/v1/holidays/1', token: $admin)->status);
    assertSame(200, $send('PUT', '/api/v1/holidays/1', holidayBody(['name' => 'Renamed']), $admin)->status);

    foreach (['manager', 'employee'] as $who) {
        $token = login($send, $who);
        assertSame(200, $send('GET', '/api/v1/holidays', token: $token)->status);
        assertSame(200, $send('GET', '/api/v1/holidays/1', token: $token)->status);
        assertSame(403, $send('POST', '/api/v1/holidays', holidayBody(), $token)->status);
        assertSame(403, $send('PUT', '/api/v1/holidays/1', holidayBody(), $token)->status);
        assertSame(403, $send('DELETE', '/api/v1/holidays/1', token: $token)->status);
    }

    assertSame(204, $send('DELETE', '/api/v1/holidays/1', token: $admin)->status);
});

test('holidays: concurrent creates of overlapping ranges: exactly one wins', function (): void {
    $folder = tempStorage();
    $repositories = repositories($folder);
    $repositories->holidayGroups()->create(['name' => 'Public', 'year' => 2027, 'description' => null]);

    $printed = writeConcurrently($folder, 'holiday', 6, 5);

    assertSame([5, 25], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(5, count($repositories->holidays()->findAll()));
});

test('holidays: concurrent moves to the same dates: exactly one wins', function (): void {
    $folder = tempStorage();
    $repositories = repositories($folder);
    $repositories->holidayGroups()->create(['name' => 'Public', 'year' => 2027, 'description' => null]);
    for ($i = 1; $i <= 6; $i++) {
        $repositories->holidays()->create(holidayFixture(['name' => "H$i", 'fromDate' => "2027-01-0$i", 'toDate' => "2027-01-0$i"]));
    }

    $printed = writeConcurrently($folder, 'holiday-move', 6, 1);

    assertSame([1, 5], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    $moved = array_filter($repositories->holidays()->findAll(), static fn (array $h): bool => $h['fromDate'] === '2027-12-30');
    assertSame(1, count($moved));
});

test('race: a holiday created during a move onto the same days is refused', function (): void {
    $folder = tempStorage();
    $repositories = repositories($folder);
    $repositories->holidayGroups()->create(['name' => 'Public', 'year' => 2027, 'description' => null]);
    $repositories->holidays()->create(holidayFixture(['holidayGroupId' => 1, 'name' => 'Old', 'fromDate' => '2027-01-01', 'toDate' => '2027-01-01']));

    assertSame(['move-holiday:ok', 'create-holiday:ConflictException'], race($folder, 'move-holiday', 'create-holiday'));
    assertSame(1, count($repositories->holidays()->findAll()));
});

/** The JSON files the migration works on. */
function jsonStorage(string $folder): array
{
    return [
        new JsonRepository('holidays', $folder),
        new JsonRepository('holiday_groups', $folder, unique: [['name', 'year']]),
        new App\Core\Storage\FileIntegrityLock($folder),
    ];
}

/** Storage as Phase 11 left it: single dates, one id already deleted. */
function phase11Holidays(): array
{
    $storage = jsonStorage(signalFolder());
    [$holidays] = $storage;
    $stamp = '2026-12-26T09:00:00+07:00';
    foreach ([['Gone', '2027-01-01', null], ['ចូលឆ្នាំ', '2027-04-14', 'First day.'], ['Next', '2028-01-01', null]] as [$name, $date, $description]) {
        $holidays->create(['name' => $name, 'date' => $date, 'description' => $description, 'createdAt' => $stamp, 'updatedAt' => $stamp]);
    }
    $holidays->delete(1);

    return [$storage, $stamp];
}

function migrate(array $storage): int
{
    return (new HolidayMigrator(...$storage))->run();
}

test('migration: old holidays keep their data and get a group per year', function (): void {
    [$storage, $stamp] = phase11Holidays();
    [$holidayStore, $groupStore] = $storage;
    // A group with the migration's name already exists, in another letter case.
    $groupStore->create(['name' => 'HOLIDAYS 2027', 'year' => 2027, 'description' => null]);

    assertSame(2, migrate($storage));

    $records = $holidayStore->findAll();
    assertSame([
        'id' => 2, 'holidayGroupId' => 1, 'name' => 'ចូលឆ្នាំ', 'fromDate' => '2027-04-14', 'toDate' => '2027-04-14',
        'numberOfDays' => 1, 'description' => 'First day.', 'createdAt' => $stamp, 'updatedAt' => $stamp,
    ], $records[0]);
    assertSame([3, 2, '2028-01-01'], [$records[1]['id'], $records[1]['holidayGroupId'], $records[1]['fromDate']]);
    assertSame(['HOLIDAYS 2027', 'Holidays 2028'], array_column($groupStore->findAll(), 'name'));
    // Ids are still not reused.
    assertSame(4, $holidayStore->create(['name' => 'x'])['id']);
});

test('migration: running it again changes nothing', function (): void {
    [$storage] = phase11Holidays();
    [$holidayStore, $groupStore, $lock] = $storage;
    migrate($storage);
    $holidays = $holidayStore->findAll();
    $groups = $groupStore->findAll();

    assertSame(0, migrate($storage));
    assertSame($holidays, $holidayStore->findAll());
    assertSame($groups, $groupStore->findAll());
});

test('migration: an old holiday still blocks its date before it is migrated', function (): void {
    [$storage] = phase11Holidays();
    [$holidayStore, $groupStore, $lock] = $storage;
    $groupStore->create(['name' => 'Public', 'year' => 2027, 'description' => null]);
    $service = new App\Modules\Holiday\Services\HolidayService($holidayStore, $groupStore, $lock);

    assertThrows(App\Core\Storage\ConflictException::class, fn () => $service->create(holidayBody()));
});

test('migration: an empty store is left alone', function (): void {
    $storage = jsonStorage(signalFolder());
    [, $groupStore] = $storage;

    assertSame(0, migrate($storage));
    assertSame([], $groupStore->findAll());
});

test('migration: a rewrite changes nothing if any record fails', function (): void {
    [$storage] = phase11Holidays();
    [$holidayStore, $groupStore, $lock] = $storage;
    $holidays = $holidayStore;
    $before = $holidays->findAll();

    assertThrows(InvalidArgumentException::class, fn () => $holidays->rewrite(
        static fn (array $h): array => $h['id'] === 2 ? ['name' => 'ok', 'id' => 2] : ['id' => 9] + $h,
    ));
    assertSame($before, $holidays->findAll());
});
