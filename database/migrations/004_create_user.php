<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'User',
    'up' => [
        <<<SQL
        CREATE TABLE `User` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(320) NOT NULL,
            password VARCHAR(255) NOT NULL,
            phone VARCHAR(30) NULL,
            roleId INT NOT NULL,
            departmentId INT NOT NULL,
            positionId INT NOT NULL,
            baseSalary DECIMAL(15,2) NOT NULL,
            hireDate DATE NOT NULL,
            status ENUM('ACTIVE','PROBATION','TERMINATED') NOT NULL,
            UNIQUE KEY uq_user_email (email),
            CONSTRAINT fk_user_role FOREIGN KEY (roleId) REFERENCES Role (id),
            CONSTRAINT fk_user_department FOREIGN KEY (departmentId) REFERENCES Department (id),
            CONSTRAINT fk_user_position FOREIGN KEY (positionId) REFERENCES `Position` (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `User`',
    ],
];
