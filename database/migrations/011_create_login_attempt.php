<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'LoginAttempt',
    'up' => [
        <<<SQL
        CREATE TABLE `LoginAttempt` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `key` CHAR(64) NOT NULL,
            failures INT NOT NULL,
            expiresAt BIGINT NOT NULL,
            UNIQUE KEY uq_loginattempt_key (`key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `LoginAttempt`',
    ],
];
