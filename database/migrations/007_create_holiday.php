<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'Holiday',
    'up' => [
        <<<SQL
        CREATE TABLE `Holiday` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            holidayGroupId INT NOT NULL,
            name VARCHAR(100) NOT NULL,
            fromDate DATE NOT NULL,
            toDate DATE NOT NULL,
            numberOfDays DECIMAL(8,1) NOT NULL,
            description VARCHAR(500) NULL,
            createdAt DATETIME NOT NULL,
            updatedAt DATETIME NOT NULL,
            KEY idx_holiday_dates (fromDate, toDate),
            CONSTRAINT fk_holiday_group FOREIGN KEY (holidayGroupId) REFERENCES HolidayGroup (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `Holiday`',
    ],
];
