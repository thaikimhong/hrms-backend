<?php

declare(strict_types=1);

return [
    // Rollback refuses to drop it while it holds rows.
    'table' => 'LeaveRequest',
    'up' => [
        <<<SQL
        CREATE TABLE `LeaveRequest` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            userId INT NOT NULL,
            leaveTypeId INT NOT NULL,
            startDate DATE NOT NULL,
            endDate DATE NOT NULL,
            totalDays DECIMAL(5,1) NOT NULL,
            reason TEXT NOT NULL,
            status ENUM('PENDING','APPROVED','REJECTED','CANCELLED') NOT NULL,
            approveBy INT NULL,
            approveAt DATETIME NULL,
            KEY idx_leaverequest_user_dates (userId, startDate, endDate),
            CONSTRAINT fk_leaverequest_user FOREIGN KEY (userId) REFERENCES `User` (id),
            CONSTRAINT fk_leaverequest_type FOREIGN KEY (leaveTypeId) REFERENCES LeaveType (id),
            CONSTRAINT fk_leaverequest_approver FOREIGN KEY (approveBy) REFERENCES `User` (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_ci
        SQL,
    ],
    'down' => [
        'DROP TABLE `LeaveRequest`',
    ],
];
