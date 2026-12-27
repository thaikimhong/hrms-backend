<?php

declare(strict_types=1);

use App\Core\Env;

// Anything but a whole number becomes 0, which LoginThrottle refuses.
$number = static fn (string $key, int $default): int => (int) filter_var(Env::get($key, (string) $default), FILTER_VALIDATE_INT);

return [
    'name' => 'HRMS API',
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Phnom_Penh'),
    // No defaults for credentials: a missing one is reported, never guessed.
    'database' => [
        'host' => Env::get('DB_HOST'),
        'port' => $number('DB_PORT', 3306),
        'name' => Env::get('DB_NAME'),
        'user' => Env::get('DB_USERNAME'),
        'password' => Env::get('DB_PASSWORD'),
    ],
    // Pages on these origins may call the API from a browser. Empty: none.
    'cors_allowed_origins' => Env::get('CORS_ALLOWED_ORIGINS', ''),
    'login_limit' => [
        'maxAttempts' => $number('LOGIN_MAX_ATTEMPTS', 5),
        'windowSeconds' => $number('LOGIN_WINDOW_SECONDS', 900),
        'lockoutSeconds' => $number('LOGIN_LOCKOUT_SECONDS', 900),
    ],
];
