<?php

/**
 * Creates and changes the database tables.
 * Usage: php bin/migrate.php [--status | --rollback [--force]]
 */

declare(strict_types=1);

use App\Core\Database\Migrator;
use App\Core\Storage\StorageException;

[, $database] = require __DIR__ . '/common.php';

$options = array_slice($argv, 1);

if (!in_array($options, [[], ['--status'], ['--rollback'], ['--rollback', '--force']], true)) {
    fwrite(STDERR, "Usage: php bin/migrate.php [--status | --rollback [--force]]\n");
    exit(1);
}

$migrator = new Migrator($database, dirname(__DIR__) . '/database/migrations');

try {
    if ($options === ['--status']) {
        echo "Database: {$database->name()}\n";
        foreach ($migrator->status() as $name => $applied) {
            echo ($applied ? '  applied  ' : '  pending  ') . "$name\n";
        }
    } elseif ($options === []) {
        $done = $migrator->migrate();
        echo $done === [] ? "Nothing to migrate.\n" : 'Applied: ' . implode(', ', $done) . "\n";
    } else {
        $done = $migrator->rollback(in_array('--force', $options, true));
        echo $done === [] ? "Nothing to roll back.\n" : 'Rolled back: ' . implode(', ', $done) . "\n";
    }
} catch (StorageException | PDOException | RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
