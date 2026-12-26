<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'Session',
    'up' => [
        <<<SQL
        CREATE TABLE `Session` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tokenHash CHAR(64) NOT NULL,
            userId INT NOT NULL,
            createdAt DATETIME NOT NULL,
            expiresAt DATETIME NOT NULL,
            revokedAt DATETIME NULL,
            UNIQUE KEY uq_session_token (tokenHash),
            CONSTRAINT fk_session_user FOREIGN KEY (userId) REFERENCES `User` (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `Session`',
    ],
];
