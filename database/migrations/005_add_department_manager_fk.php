<?php

declare(strict_types=1);

return [
    'up' => [
        'ALTER TABLE Department ADD CONSTRAINT fk_department_manager FOREIGN KEY (managerId) REFERENCES `User` (id)',
    ],
    'down' => [
        'ALTER TABLE Department DROP FOREIGN KEY fk_department_manager',
    ],
];
