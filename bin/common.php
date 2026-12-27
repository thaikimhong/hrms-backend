<?php

/** Shared by the command-line scripts. Returns the configuration and the database. */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Database\Database;
use App\Core\Env;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__) . '/src');

// Keeps passwords out of any stack trace printed by an unexpected error.
ini_set('zend.exception_ignore_args', '1');

// A message instead of a stack trace, e.g. when the database is down.
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
});

Env::load(dirname(__DIR__) . '/.env');
$config = require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set($config['timezone']);

return [$config, new Database($config['database'])];
