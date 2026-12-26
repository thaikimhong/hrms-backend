<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'Position',
    'up' => [
        <<<SQL
        CREATE TABLE `Position` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            description VARCHAR(500) NULL,
            departmentId INT NOT NULL,
            UNIQUE KEY uq_position_department_name (departmentId, name),
            CONSTRAINT fk_position_department FOREIGN KEY (departmentId) REFERENCES Department (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `Position`',
    ],
];
