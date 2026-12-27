<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'HolidayGroup',
    'up' => [
        <<<SQL
        CREATE TABLE `HolidayGroup` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            year SMALLINT NOT NULL,
            description VARCHAR(500) NULL,
            UNIQUE KEY uq_holidaygroup_name_year (name, year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `HolidayGroup`',
    ],
];
