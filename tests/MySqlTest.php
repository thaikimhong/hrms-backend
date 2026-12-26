<?php

/** What only the database layer does. The module tests already run on MySQL. */

declare(strict_types=1);

use App\Core\Database\Database;
use App\Core\Database\Migrator;
use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Storage\StorageException;

function migrator(): Migrator
{
    return new Migrator(testDatabase(), dirname(__DIR__) . '/database/migrations');
}

/** @return list<string> */
function tableNames(): array
{
    return testDatabase()->pdo()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

test('mysql: migrations build the whole schema from nothing and can be rolled back', function (): void {
    tempStorage();
    $all = array_keys(migrator()->status());

    assertSame(array_reverse($all), migrator()->rollback());
    assertSame(['migrations'], tableNames());
    assertSame(array_fill_keys($all, false), migrator()->status());

    assertSame($all, migrator()->migrate());
    assertSame([], migrator()->migrate());
    assertSame(array_fill_keys($all, true), migrator()->status());

    $rows = testDatabase()->pdo()->query(
        "SELECT DISTINCT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'migrations'",
    )->fetchAll(PDO::FETCH_NUM);
    assertSame([['InnoDB', 'utf8mb4_0900_as_ci']], $rows);
});

test('mysql: rollback refuses to delete data unless forced', function (): void {
    seedRoles(repositories(tempStorage()));
    $before = tableNames();

    $e = assertThrows(RuntimeException::class, fn () => migrator()->rollback());
    assertSame(true, str_contains($e->getMessage(), 'Role'));
    assertSame($before, tableNames());
    assertSame(3, count(repositories()->roles()->findAll()));

    migrator()->rollback(force: true);
    assertSame(['migrations'], tableNames());
    migrator()->migrate();
});

test('mysql: a table that no migration created is never touched', function (): void {
    tempStorage();
    migrator()->rollback();
    testDatabase()->pdo()->exec('CREATE TABLE `User` (mine INT)');
    testDatabase()->pdo()->exec('INSERT INTO `User` VALUES (7)');

    try {
        $e = assertThrows(RuntimeException::class, fn () => migrator()->migrate());
        assertSame(true, str_contains($e->getMessage(), 'already exists'));
        // Checked before anything was created.
        $tables = tableNames();
        sort($tables);
        assertSame(['User', 'migrations'], $tables);
        assertSame(7, (int) testDatabase()->pdo()->query('SELECT mine FROM `User`')->fetchColumn());
    } finally {
        testDatabase()->pdo()->exec('DROP TABLE `User`');
        migrator()->migrate();
    }
});

test('mysql: records come back with the same types', function (): void {
    $repositories = repositories(tempStorage());
    seedRoles($repositories);
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
    $repositories->positions()->create(['name' => 'Developer', 'description' => null, 'departmentId' => 1]);
    $user = $repositories->users()->create(userFixture(['baseSalary' => 1234.5, 'name' => "សុខ O'Brien"]));
    $type = $repositories->leaveTypes()->create(leaveTypeFixture(['isPaid' => false]));
    $request = $repositories->leaveRequests()->create(leaveRequestFixture(['totalDays' => 3]));

    assertSame([1, 1234.5, "សុខ O'Brien", null], [$user['id'], $user['baseSalary'], $user['name'], $user['phone']]);
    assertSame([false, true], [$type['isPaid'], $type['requiresApproval']]);
    assertSame([3, '2027-05-03', null], [$request['totalDays'], $request['startDate'], $request['approveAt']]);
    assertSame('2026-12-01T00:00:00+07:00', $type['createdAt']);
    // A time written with another offset is the same moment in the app's time zone.
    $changed = $repositories->leaveTypes()->update(1, ['updatedAt' => '2026-12-31T20:00:00+00:00']);
    assertSame('2027-01-01T03:00:00+07:00', $changed['updatedAt']);
});

test('mysql: values are data, never SQL, and field names are fixed', function (): void {
    $repositories = repositories(tempStorage());
    $name = "x'; DROP TABLE `Role`; --";
    $repositories->departments()->create(['name' => $name, 'managerId' => null]);

    assertSame($name, $repositories->departments()->findById(1)['name']);
    assertSame(true, in_array('Role', tableNames(), true));
    assertThrows(InvalidArgumentException::class, fn () => $repositories->departments()->create(['name`,`id' => 'x']));
});

test('mysql: unique and foreign key constraints back up the services', function (): void {
    $repositories = repositories(tempStorage());
    seedRoles($repositories);
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);

    $e = assertThrows(DuplicateValueException::class, fn () => $repositories->departments()->create(['name' => 'it', 'managerId' => null]));
    assertSame(['name'], $e->fields);
    // Accents make a different name, as they did in the JSON files.
    $repositories->departments()->create(['name' => 'Resume', 'managerId' => null]);
    $repositories->departments()->create(['name' => 'Résumé', 'managerId' => null]);

    assertThrows(ConflictException::class, fn () => $repositories->positions()->create(['name' => 'A', 'description' => null, 'departmentId' => 99]));
    $repositories->positions()->create(['name' => 'A', 'description' => null, 'departmentId' => 1]);
    assertThrows(ConflictException::class, fn () => $repositories->departments()->delete(1));
});

test('mysql: an operation that fails inside the lock leaves nothing behind', function (): void {
    $repositories = repositories(tempStorage());
    $lock = $repositories->integrityLock();

    assertThrows(RuntimeException::class, fn () => $lock->run(function () use ($repositories, $lock): void {
        $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
        $lock->run(fn () => $repositories->departments()->create(['name' => 'HR', 'managerId' => null]));

        throw new RuntimeException('boom');
    }));

    assertSame([], $repositories->departments()->findAll());
    assertSame(false, testDatabase()->pdo()->inTransaction());
});

test('mysql: a conditional update compares letter case and changes nothing on a mismatch', function (): void {
    $repositories = repositories(tempStorage());
    $departments = $repositories->departments();
    $departments->create(['name' => 'Sales', 'managerId' => null]);

    assertThrows(ConflictException::class, fn () => $departments->updateIfMatches(1, ['name' => 'sales'], ['name' => 'X']));
    assertSame('Sales', $departments->findById(1)['name']);
    assertSame('X', $departments->updateIfMatches(1, ['name' => 'Sales', 'managerId' => null], ['name' => 'X'])['name']);
    assertSame(null, $departments->updateIfMatches(9, ['name' => 'X'], ['name' => 'Y']));
});

test('mysql: the seed command with demo data can be repeated', function (): void {
    tempStorage();
    $run = static fn (): string => (string) shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/seed.php') . ' --demo',
    );
    $counts = static fn (): array => array_map(
        static fn (string $name): int => count(repositories()->$name()->findAll()),
        ['roles', 'leaveTypes', 'departments', 'positions', 'holidayGroups', 'holidays', 'users'],
    );

    assertSame(true, str_contains($run(), 'Created leave types: Annual Leave, Sick Leave, Unpaid Leave'));
    assertSame([3, 3, 2, 3, 1, 3, 0], $counts());
    assertSame(true, str_contains($run(), 'Demo records created: 0'));
    assertSame([3, 3, 2, 3, 1, 3, 0], $counts());
});

test('mysql: a connection failure does not reveal the password', function (): void {
    $config = (require dirname(__DIR__) . '/config/app.php')['database'];

    $e = assertThrows(StorageException::class, fn () => (new Database(['password' => 'wrong-secret-value'] + $config))->pdo());
    assertSame(false, str_contains((string) $e, 'wrong-secret-value'));
    assertThrows(StorageException::class, fn () => (new Database(['user' => null] + $config))->pdo());
});
