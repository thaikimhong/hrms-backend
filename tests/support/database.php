<?php

/** The test database. Also loaded by the processes that the race tests start. */

declare(strict_types=1);

use App\Core\Database\Database;
use App\Core\Env;
use App\Modules\Repositories;

const TEST_DATABASE = 'hrms_test';

// Child processes, including bin/ scripts, inherit these.
putenv('DB_NAME=' . TEST_DATABASE);

Env::load(dirname(__DIR__, 2) . '/.env');
date_default_timezone_set((require dirname(__DIR__, 2) . '/config/app.php')['timezone']);

function testDatabase(): Database
{
    static $database = null;

    return $database ??= new Database((require dirname(__DIR__, 2) . '/config/app.php')['database']);
}

/** The repositories on the test database, keeping whatever it holds. */
function repositories(string $unused = ''): Repositories
{
    return new Repositories(testDatabase());
}

/** Empties every table and restarts the ids at 1. */
function resetDatabase(): void
{
    $database = testDatabase();

    // Never empty a database that is not for tests, whatever the settings say.
    if (!str_ends_with($database->name(), '_test')) {
        throw new RuntimeException("Refusing to empty {$database->name()}.");
    }

    $pdo = $database->pdo();
    // Departments and users refer to each other.
    $pdo->exec('UPDATE Department SET managerId = NULL');

    // Children before parents.
    foreach (['LeaveRequest', 'Session', 'LoginAttempt', 'Holiday', 'HolidayGroup', 'LeaveType', 'User', 'Position', 'Department', 'Role'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
        $pdo->exec("ALTER TABLE `$table` AUTO_INCREMENT = 1");
    }
}
