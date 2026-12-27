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
    resetDatabase();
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
    seedRoles(freshRepositories());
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
    resetDatabase();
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
    $repositories = freshRepositories();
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
    $repositories = freshRepositories();
    $name = "x'; DROP TABLE `Role`; --";
    $repositories->departments()->create(['name' => $name, 'managerId' => null]);

    assertSame($name, $repositories->departments()->findById(1)['name']);
    assertSame(true, in_array('Role', tableNames(), true));
    assertThrows(InvalidArgumentException::class, fn () => $repositories->departments()->create(['name`,`id' => 'x']));
});

test('mysql: unique and foreign key constraints back up the services', function (): void {
    $repositories = freshRepositories();
    seedRoles($repositories);
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);

    $e = assertThrows(DuplicateValueException::class, fn () => $repositories->departments()->create(['name' => 'it', 'managerId' => null]));
    assertSame(['name'], $e->fields);
    // Accents make a different name.
    $repositories->departments()->create(['name' => 'Resume', 'managerId' => null]);
    $repositories->departments()->create(['name' => 'Résumé', 'managerId' => null]);

    assertThrows(ConflictException::class, fn () => $repositories->positions()->create(['name' => 'A', 'description' => null, 'departmentId' => 99]));
    $repositories->positions()->create(['name' => 'A', 'description' => null, 'departmentId' => 1]);
    assertThrows(ConflictException::class, fn () => $repositories->departments()->delete(1));
});

test('mysql: an operation that fails inside the lock leaves nothing behind', function (): void {
    $repositories = freshRepositories();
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
    $repositories = freshRepositories();
    $departments = $repositories->departments();
    $departments->create(['name' => 'Sales', 'managerId' => null]);

    assertThrows(ConflictException::class, fn () => $departments->updateIfMatches(1, ['name' => 'sales'], ['name' => 'X']));
    assertSame('Sales', $departments->findById(1)['name']);
    assertSame('X', $departments->updateIfMatches(1, ['name' => 'Sales', 'managerId' => null], ['name' => 'X'])['name']);
    assertSame(null, $departments->updateIfMatches(9, ['name' => 'X'], ['name' => 'Y']));
});

test('mysql: the seed command with demo data can be repeated', function (): void {
    resetDatabase();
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

test('mysql: the schema has the expected keys, references and indexes', function (): void {
    $pdo = testDatabase()->pdo();
    $keys = $pdo->query(
        "SELECT CONCAT(TABLE_NAME, IF(NON_UNIQUE, ' index ', ' unique '), INDEX_NAME, ' (',
                GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), ')')
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND (NON_UNIQUE = 0 OR INDEX_NAME LIKE 'idx\_%')
         GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE",
    )->fetchAll(PDO::FETCH_COLUMN);
    $references = $pdo->query(
        "SELECT CONCAT(k.TABLE_NAME, '.', k.COLUMN_NAME, ' -> ', k.REFERENCED_TABLE_NAME, ' ', r.DELETE_RULE)
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL",
    )->fetchAll(PDO::FETCH_COLUMN);

    $tables = ['Department', 'Holiday', 'HolidayGroup', 'IntegrityLock', 'LeaveRequest', 'LeaveType',
        'LoginAttempt', 'Position', 'Role', 'Session', 'User', 'migrations'];
    $expected = array_map(static fn (string $t): string => "$t unique PRIMARY (" . ($t === 'migrations' ? 'name' : 'id') . ')', $tables);
    array_push(
        $expected,
        'Department unique uq_department_manager (managerId)',
        'Department unique uq_department_name (name)',
        'Holiday index idx_holiday_dates (fromDate,toDate)',
        'HolidayGroup unique uq_holidaygroup_name_year (name,year)',
        'LeaveRequest index idx_leaverequest_user_dates (userId,startDate,endDate)',
        'LeaveType unique uq_leavetype_name (name)',
        'LoginAttempt unique uq_loginattempt_key (key)',
        'Position unique uq_position_department_name (departmentId,name)',
        'Role unique uq_role_name (name)',
        'Session unique uq_session_token (tokenHash)',
        'User unique uq_user_email (email)',
    );
    sort($keys);
    sort($expected);
    assertSame($expected, $keys);

    sort($references);
    assertSame([
        'Department.managerId -> User NO ACTION',
        'Holiday.holidayGroupId -> HolidayGroup NO ACTION',
        'LeaveRequest.approveBy -> User NO ACTION',
        'LeaveRequest.leaveTypeId -> LeaveType NO ACTION',
        'LeaveRequest.userId -> User NO ACTION',
        'Position.departmentId -> Department NO ACTION',
        'Session.userId -> User CASCADE',
        'User.departmentId -> Department NO ACTION',
        'User.positionId -> Position NO ACTION',
        'User.roleId -> Role NO ACTION',
    ], $references);
});

/** Runs migration files written for one test, then removes whatever they made. */
function withMigrations(array $files, Closure $body): void
{
    $directory = signalFolder();
    mkdir($directory, 0775, true);
    foreach ($files as $name => [$up, $down]) {
        file_put_contents("$directory/$name.php", '<?php return ' . var_export(compact('up', 'down'), true) . ';');
    }

    try {
        $body(new Migrator(testDatabase(), $directory));
    } finally {
        testDatabase()->pdo()->exec('DROP TABLE IF EXISTS first_table, half_table');
        testDatabase()->pdo()->exec("DELETE FROM migrations WHERE name LIKE '9%'");
    }
}

test('mysql: a migration that fails half way is undone and can run again', function (): void {
    withMigrations([
        '901_first' => [['CREATE TABLE first_table (id INT)'], ['DROP TABLE first_table']],
        '902_half' => [['CREATE TABLE half_table (id INT)', 'INSERT INTO nowhere VALUES (1)'], ['DROP TABLE half_table']],
    ], function (Migrator $migrator): void {
        foreach ([1, 2] as $attempt) {
            $e = assertThrows(PDOException::class, fn () => $migrator->migrate());
            // The same error both times: nothing left behind gets in the way.
            assertSame(true, str_contains($e->getMessage(), 'nowhere'));
            assertSame([false, true], [in_array('half_table', tableNames(), true), in_array('first_table', tableNames(), true)]);
            assertSame(['901_first' => true, '902_half' => false], $migrator->status());
        }
    });
});

test('mysql: a failing first statement never runs the undo step', function (): void {
    testDatabase()->pdo()->exec('CREATE TABLE half_table (id INT)');

    withMigrations(
        ['901_half' => [['CREATE TABLE half_table (id INT)'], ['DROP TABLE half_table']]],
        function (Migrator $migrator): void {
            assertThrows(PDOException::class, fn () => $migrator->migrate());
            assertSame(true, in_array('half_table', tableNames(), true));
        },
    );
});

test('mysql: seeding again keeps edited records and refuses a mistyped option', function (): void {
    resetDatabase();
    $run = static function (string $option): array {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/seed.php') . " $option 2>&1", $lines, $code);

        return [$code, implode("\n", $lines)];
    };

    assertSame([1, 'Usage: php bin/seed.php [--demo]'], $run('--dmeo'));
    assertSame([], repositories()->roles()->findAll());

    assertSame(0, $run('')[0]);
    assertSame([3, 3, 0], [count(repositories()->roles()->findAll()), count(repositories()->leaveTypes()->findAll()), count(repositories()->departments()->findAll())]);

    repositories()->roles()->update(1, ['description' => 'Edited']);
    repositories()->leaveTypes()->update(1, ['isPaid' => false, 'description' => 'Edited']);
    $before = [repositories()->roles()->findAll(), repositories()->leaveTypes()->findAll()];

    assertSame(0, $run('--demo')[0]);
    assertSame($before, [repositories()->roles()->findAll(), repositories()->leaveTypes()->findAll()]);
});
