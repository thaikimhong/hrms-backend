<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'Department',
    'up' => [
        <<<SQL
        CREATE TABLE `Department` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            managerId INT NULL,
            UNIQUE KEY uq_department_name (name),
            UNIQUE KEY uq_department_manager (managerId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `Department`',
    ],
];
