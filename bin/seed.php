<?php

/**
 * Creates the data the application needs. Safe to run again.
 * Usage: php bin/seed.php [--demo]     --demo also adds sample departments and holidays
 */

declare(strict_types=1);

use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\DemoData;
use App\Modules\LeaveType\DefaultLeaveTypes;
use App\Modules\LeaveType\Services\LeaveTypeService;
use App\Modules\Repositories;
use App\Modules\Role\RoleSeeder;

[, $database] = require __DIR__ . '/common.php';

$options = array_slice($argv, 1);

if (!in_array($options, [[], ['--demo']], true)) {
    fwrite(STDERR, "Usage: php bin/seed.php [--demo]\n");
    exit(1);
}

$repositories = new Repositories($database);
$lock = $repositories->integrityLock();

$roles = (new RoleSeeder($repositories->roles(), $lock))->seed();
echo $roles === [] ? "Roles already exist.\n" : 'Created roles: ' . implode(', ', $roles) . "\n";

$types = (new DefaultLeaveTypes(
    new LeaveTypeService($repositories->leaveTypes(), $lock, $repositories->leaveRequests()),
    $repositories->leaveTypes(),
    $lock,
))->seed();
echo $types === [] ? "Leave types already exist.\n" : 'Created leave types: ' . implode(', ', $types) . "\n";

if ($options === ['--demo']) {
    echo 'Demo records created: ' . (new DemoData($repositories))->seed() . "\n";
}

if (!AdminProvisionerFactory::create($repositories)->adminExists()) {
    echo "There is no administrator yet. Next, run bin/create-admin.php.\n";
}
