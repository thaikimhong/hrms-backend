<?php

declare(strict_types=1);

return [
    'up' => [
        <<<SQL
        CREATE TABLE `IntegrityLock` (
            id INT NOT NULL PRIMARY KEY
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
        'INSERT INTO IntegrityLock (id) VALUES (1)',
    ],
    'down' => [
        'DROP TABLE `IntegrityLock`',
    ],
];
