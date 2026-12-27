<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'Role',
    'up' => [
        <<<SQL
        CREATE TABLE `Role` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(20) NOT NULL,
            description VARCHAR(500) NULL,
            UNIQUE KEY uq_role_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `Role`',
    ],
];
