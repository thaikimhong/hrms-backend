# Human Resource Management System (HRMS) — Technical & Functional Specification

---

## 1. What is HRMS?
The **Human Resource Management System (HRMS)** is a standalone web application designed to centralize employee records, organizational hierarchy, public holidays, role-based permissions, and leave approval workflows in a single system. Because it operates independently rather than as a submodule of another platform, it maintains its own authentication, Role-Based Access Control (RBAC), and relational database.

---

## 2. Why We Build It
* **Single Source of Truth:** Replaces scattered spreadsheets and manual tracking with one structured directory for employees, departments, and job positions.
* **Enforced Approval Accountability:** Guarantees that every leave request is routed strictly to the employee's designated department manager (`Department.managerId`), preventing unauthorized approvals or missed requests.
* **Accurate Leave Day Calculation:** Separates company/public holidays (`HolidayGroup` & `Holiday`) from personal leave days so weekends and public holidays are handled consistently.
* **Clear Role Separation (RBAC):** Protects sensitive HR actions (such as managing departments, salary fields, and holiday calendars) from regular employee accounts while keeping self-service simple.

---

## 3. How It Works (System Overview)
1. **Access & RBAC Layer:** Every user authenticates with an account linked to a `Role` (`ADMIN`, `MANAGER`, or `EMPLOYEE`). Backend middleware checks the user's role and department ownership before allowing read/write operations.
2. **Organization Structure:** `Admin` sets up `Department` records, creates `Position` records under each department, registers `User` accounts with their assigned department, position, and role, and links a `managerId` to each department.
3. **Holiday & Leave Configuration:** `Admin` defines reusable `LeaveType` options (e.g., Annual Leave, Sick Leave, Unpaid Leave) and creates annual `HolidayGroup` containers populated with single-day or multi-day `Holiday` records.
4. **Self-Service & Approval Loop:** Employees view public holidays and submit `LeaveRequest` entries; department managers review and approve/reject pending requests exclusively for members of their own department.

---

## 4. Role-Based Access Control (RBAC) Matrix

| Feature / Resource | ADMIN (HR) | MANAGER (Dept Head) | EMPLOYEE |
| :--- | :--- | :--- | :--- |
| **Roles & Permissions** | Full CRUD | Read-only | No access |
| **Users (Employees)** | Full CRUD (incl. `baseSalary`, `status`, `roleId`) | View own department members (basic info) | View own profile only |
| **Departments & Positions** | Full CRUD (assign `managerId`) | Read-only | Read-only |
| **Holiday Groups & Holidays** | Full CRUD | View list / calendar | View list / calendar |
| **Leave Types** | Full CRUD | Read-only (select in form) | Read-only (select in form) |
| **Leave Requests** | View all / Override if needed | Approve / Reject own department requests + Create own | Create & view own requests only |

---

## 5. Database Schema (Relational Tables)

### `Role`
Defines system access levels for RBAC.
* `id` (PK)
* `name` (e.g., `ADMIN`, `MANAGER`, `EMPLOYEE`)
* `description`

### `User`
Standalone employee account and HR profile table.
* `id` (PK)
* `name`
* `email` (Unique)
* `password` (Hashed)
* `phone`
* `roleId` (FK → `Role.id`)
* `departmentId` (FK → `Department.id`)
* `positionId` (FK → `Position.id`)
* `baseSalary`
* `hireDate`
* `status` (e.g., `ACTIVE`, `PROBATION`, `TERMINATED`)

### `Department`
Stores organizational units and designates each department's manager.
* `id` (PK)
* `name`
* `managerId` (FK → `User.id`, Nullable)

### `Position`
Stores job titles scoped to a specific department.
* `id` (PK)
* `name`
* `description`
* `departmentId` (FK → `Department.id`)

### `HolidayGroup`
Container grouping public/company holidays by year or policy (e.g., *Public Holidays in Cambodia 2026*).
* `id` (PK)
* `name`
* `year`
* `description`

### `Holiday`
Individual single-day or multi-day holiday entries belonging to a `HolidayGroup`.
* `id` (PK)
* `holidayGroupId` (FK → `HolidayGroup.id`)
* `name`
* `fromDate`
* `toDate`
* `numberOfDays`
* `description`

### `LeaveType`
Defines categories of leave and whether they are paid or unpaid.
* `id` (PK)
* `name` (e.g., Annual Leave, Sick Leave, Unpaid Leave)
* `isPaid` (Boolean)
* `description`

### `LeaveRequest`
Tracks employee leave applications and manager approval decisions.
* `id` (PK)
* `userId` (FK → `User.id` — requester)
* `leaveTypeId` (FK → `LeaveType.id`)
* `startDate`
* `endDate`
* `totalDays`
* `reason`
* `status` (`PENDING`, `APPROVED`, `REJECTED`)
* `approveBy` (FK → `User.id`, Nullable — approving department manager)
* `approveAt` (Timestamp, Nullable)

---

## Implementation rules: roles and salary

* `ADMIN`, `MANAGER` and `EMPLOYEE` cannot be renamed or deleted, because permissions are checked by name. An added role has no permissions of its own.
* `baseSalary` stays in the schema but the application does not use it. This replaces its mention in the RBAC matrix.

---

## Implementation rules: holidays

Decisions for what the schema above leaves open. They do not change it.

* `numberOfDays` is calculated by the server as calendar days, both ends included. Weekends count.
* No two holidays share a day, across all groups, because nothing assigns a group to a department or employee.
* A holiday's `fromDate` is in its group's `year`; `toDate` may run into the next year.
* A `HolidayGroup` `name` is unique within a `year`. A group with holidays cannot be deleted or change its year.
* `Holiday` records also carry `createdAt` and `updatedAt`.

---

## Implementation rules: leave requests

Decisions for what the schema above leaves open. They do not change its fields or relationships.

* `status` also has `CANCELLED`. Only the requester may cancel, and only while `PENDING`. All statuses but `PENDING` are final.
* `approveBy` and `approveAt` record who decided and when, for a rejection too.
* ADMIN may decide any request, a MANAGER those of the department they manage. Nobody decides their own.
* `totalDays` is calculated by the server: Saturdays, Sundays and holidays of every group are not counted. It is not recalculated later.
* `reason` is required (max 500). A period has at least one working day and at most 366 calendar days.
* One user's `PENDING` and `APPROVED` requests cannot overlap.

---

## 6. Entity-Relationship Diagram (ERD)

```mermaid
erDiagram
    Role ||--o{ User : "assigns"
    Department ||--o{ Position : "contains"
    Department ||--o{ User : "employs"
    User ||--o| Department : "manages (managerId)"
    Position ||--o{ User : "assigned_to"
    HolidayGroup ||--o{ Holiday : "includes"
    User ||--o{ LeaveRequest : "submits (userId)"
    User ||--o{ LeaveRequest : "approves (approveBy)"
    LeaveType ||--o{ LeaveRequest : "categorizes"

    Role {
        int id PK
        string name
        string description
    }

    User {
        int id PK
        string name
        string email
        string password
        string phone
        int roleId FK
        int departmentId FK
        int positionId FK
        decimal baseSalary
        date hireDate
        string status
    }

    Department {
        int id PK
        string name
        int managerId FK
    }

    Position {
        int id PK
        string name
        string description
        int departmentId FK
    }

    HolidayGroup {
        int id PK
        string name
        int year
        string description
    }

    Holiday {
        int id PK
        int holidayGroupId FK
        string name
        date fromDate
        date toDate
        decimal numberOfDays
        string description
    }

    LeaveType {
        int id PK
        string name
        boolean isPaid
        string description
    }

    LeaveRequest {
        int id PK
        int userId FK
        int leaveTypeId FK
        date startDate
        date endDate
        decimal totalDays
        text reason
        string status
        int approveBy FK
        datetime approveAt
    }