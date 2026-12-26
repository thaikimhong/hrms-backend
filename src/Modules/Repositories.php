<?php

declare(strict_types=1);

namespace App\Modules;

use App\Core\Database\Database;
use App\Core\Database\MySqlIntegrityLock;
use App\Core\Database\MySqlRepository as Table;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;

/**
 * The only place that builds repositories, so each collection always has the same
 * table, column types and unique indexes. Columns are listed in response order.
 */
final class Repositories
{
    public function __construct(private readonly Database $database)
    {
    }

    public function departments(): RepositoryInterface
    {
        // managerId is unique because the ERD lets a user manage at most one department.
        return new Table($this->database, 'Department', [
            'name' => Table::TEXT,
            'managerId' => Table::INT,
        ], ['uq_department_name' => ['name'], 'uq_department_manager' => ['managerId']]);
    }

    public function holidayGroups(): RepositoryInterface
    {
        return new Table($this->database, 'HolidayGroup', [
            'name' => Table::TEXT,
            'year' => Table::INT,
            'description' => Table::TEXT,
        ], ['uq_holidaygroup_name_year' => ['name', 'year']]);
    }

    public function holidays(): RepositoryInterface
    {
        // Overlapping dates cannot be declared as an index; HolidayService checks them.
        return new Table($this->database, 'Holiday', [
            'holidayGroupId' => Table::INT,
            'name' => Table::TEXT,
            'fromDate' => Table::TEXT,
            'toDate' => Table::TEXT,
            'numberOfDays' => Table::DAYS,
            'description' => Table::TEXT,
            'createdAt' => Table::DATETIME,
            'updatedAt' => Table::DATETIME,
        ]);
    }

    /** Guards rules that span several tables. */
    public function integrityLock(): IntegrityLock
    {
        return new MySqlIntegrityLock($this->database);
    }

    public function leaveRequests(): RepositoryInterface
    {
        // Overlapping dates are checked by LeaveRequestService.
        return new Table($this->database, 'LeaveRequest', [
            'userId' => Table::INT,
            'leaveTypeId' => Table::INT,
            'startDate' => Table::TEXT,
            'endDate' => Table::TEXT,
            'totalDays' => Table::DAYS,
            'reason' => Table::TEXT,
            'status' => Table::TEXT,
            'approveBy' => Table::INT,
            'approveAt' => Table::DATETIME,
        ]);
    }

    public function leaveTypes(): RepositoryInterface
    {
        return new Table($this->database, 'LeaveType', [
            'name' => Table::TEXT,
            'description' => Table::TEXT,
            'isPaid' => Table::BOOL,
            'requiresApproval' => Table::BOOL,
            'createdAt' => Table::DATETIME,
            'updatedAt' => Table::DATETIME,
        ], ['uq_leavetype_name' => ['name']]);
    }

    public function loginAttempts(): RepositoryInterface
    {
        return new Table($this->database, 'LoginAttempt', [
            'key' => Table::TEXT,
            'failures' => Table::INT,
            'expiresAt' => Table::INT,
        ], ['uq_loginattempt_key' => ['key']]);
    }

    public function positions(): RepositoryInterface
    {
        return new Table($this->database, 'Position', [
            'name' => Table::TEXT,
            'description' => Table::TEXT,
            'departmentId' => Table::INT,
        ], ['uq_position_department_name' => ['departmentId', 'name']]);
    }

    public function roles(): RepositoryInterface
    {
        return new Table($this->database, 'Role', [
            'name' => Table::TEXT,
            'description' => Table::TEXT,
        ], ['uq_role_name' => ['name']]);
    }

    public function sessions(): RepositoryInterface
    {
        return new Table($this->database, 'Session', [
            'tokenHash' => Table::TEXT,
            'userId' => Table::INT,
            'createdAt' => Table::DATETIME,
            'expiresAt' => Table::DATETIME,
            'revokedAt' => Table::DATETIME,
        ], ['uq_session_token' => ['tokenHash']]);
    }

    public function users(): RepositoryInterface
    {
        return new Table($this->database, 'User', [
            'name' => Table::TEXT,
            'email' => Table::TEXT,
            'password' => Table::TEXT,
            'phone' => Table::TEXT,
            'roleId' => Table::INT,
            'departmentId' => Table::INT,
            'positionId' => Table::INT,
            'baseSalary' => Table::DECIMAL,
            'hireDate' => Table::TEXT,
            'status' => Table::TEXT,
        ], ['uq_user_email' => ['email']]);
    }
}
