<?php

/**
 * One-time conversion of Phase 11 holidays. Safe to run again.
 * Usage: docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/migrate-holidays.php
 */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Env;
use App\Core\Storage\FileIntegrityLock;
use App\Core\Storage\JsonRepository;
use App\Modules\Holiday\HolidayMigrator;

if (PHP_SAPI !== 'cli') {
    exit;
}

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/src/Core/Autoloader.php';
Autoloader::register('App\\', BASE_PATH . '/src');

Env::load(BASE_PATH . '/.env');
$config = require BASE_PATH . '/config/app.php';
date_default_timezone_set($config['timezone']);

$holidays = new JsonRepository('holidays', $config['storage_path']);

// Otherwise a second run would write a backup of already converted data.
$old = array_filter($holidays->findAll(), static fn (array $h): bool => array_key_exists('date', $h));
if ($old === []) {
    echo "Nothing to convert.\n";
    exit;
}

// A copy to go back to, in storage/data (not committed).
$file = "{$config['storage_path']}/holidays.json";
if (is_file($file)) {
    $backup = "$file." . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.bak';
    if (!copy($file, $backup)) {
        fwrite(STDERR, "Cannot write the backup $backup. Nothing was changed.\n");
        exit(1);
    }
    echo "Backup: $backup\n";
}

$count = (new HolidayMigrator(
    $holidays,
    new JsonRepository('holiday_groups', $config['storage_path'], unique: [['name', 'year']]),
    new FileIntegrityLock($config['storage_path']),
))->run();

echo "Converted $count holiday(s).\n";
