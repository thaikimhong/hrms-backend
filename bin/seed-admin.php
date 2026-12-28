<?php

/**
 * Creates the first ADMIN from ADMIN_EMAIL and ADMIN_PASSWORD, without asking.
 * Safe to run again: it does nothing once an administrator exists.
 * Usage: php bin/seed-admin.php
 */

declare(strict_types=1);

use App\Core\Env;
use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\Repositories;

[, $database] = require __DIR__ . '/common.php';

$email = (string) Env::get('ADMIN_EMAIL');
$password = (string) Env::get('ADMIN_PASSWORD');

if ($email === '' || $password === '') {
    echo "ADMIN_EMAIL or ADMIN_PASSWORD is empty: no administrator seeded.\n";
    exit(0);
}

$provisioner = AdminProvisionerFactory::create(new Repositories($database));

if ($provisioner->adminExists()) {
    echo "An administrator already exists.\n";
    exit(0);
}

$provisioner->create(
    ['name' => 'Administrator', 'email' => $email, 'password' => $password, 'hireDate' => date('Y-m-d')],
    'Administration',
    'Administrator',
);

echo "Administrator $email created.\n";
