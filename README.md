# Human Resource Management System

A backend-only REST API written in plain PHP 8.3, with no framework and no Composer packages. Its structure is inspired by ExpressJS and NestJS, and it exists partly to learn how a backend works internally.

All responses are JSON. Data is stored in MySQL 8.4. The frontend is a separate project.

## Status

| Feature | State |
|---|---|
| Routing, middleware, validation, error handling | Done |
| MySQL storage, migrations and seeders | Done |
| Departments, positions, users and roles | Done |
| Authentication and role-based access | Done |
| Swagger UI / OpenAPI | Done |
| Holiday groups, holidays and leave types | Done |
| Leave requests (request, approve, reject, cancel) | Done |
| Login rate limiting, last-administrator protection | Done |
| CORS for a configured frontend origin | Done |

This is a development project. Do not expose it to an untrusted network: it serves plain HTTP. See [Security](#security).

## Requirements

- Docker with Docker Compose

The project has its own `Dockerfile` and `docker-compose.yml` (compose project `hrms`):

| Service | What | Address on the host |
|---|---|---|
| `web` | PHP 8.3 + Apache with `pdo_mysql` | http://localhost:8090 |
| `hrms-db` | MySQL 8.4, data in the volume `hrms_db_data` | `127.0.0.1:3307` |

The folder name matters: `public/.htaccess` and `docker-compose.yml` contain it. Change both if you rename the project. `mod_rewrite` is not needed.

## Getting started

Run these from the project folder. PowerShell, Command Prompt, Linux and macOS run them as written. **In Git Bash, run `export MSYS_NO_PATHCONV=1` first**, or it rewrites `/var/www/...` into a Windows path and PHP answers `Could not open input file`.

First copy `.env.example` to `.env` and set `DB_USERNAME`, `DB_PASSWORD` and `DB_ROOT_PASSWORD`. MySQL reads them only when its volume is first created, so choose them before the first start.

```bash
# 1. Start the containers (waits for MySQL)
docker compose up -d --build

# 2. Create the tables
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/migrate.php

# 3. Create the roles and the default leave types (safe to repeat)
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/seed.php

# 4. Create the first administrator
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/create-admin.php
```

**Step 4** asks for these values. There are no defaults, and there is no way to register an administrator over HTTP.

| Question | Rule |
|---|---|
| Full name | letters, spaces, apostrophes, periods and hyphens |
| Email | a valid address; you sign in with it |
| Password, twice | 8+ characters with a letter and a digit, at most 72 bytes; not shown while typing |
| Department, position | created if they do not exist, reused if they do |
| Hire date | `YYYY-MM-DD` |

A rejected answer is asked again. The command only adds records, and it refuses to run while an ACTIVE administrator exists.

**Step 5: sign in and verify.** Either use the [API docs page](#api-docs-swagger), or run this in PowerShell (it asks for your email as the user name, so the password stays out of your history):

```powershell
$base = "http://localhost:8090/human-resource-management-system/public"
$c = Get-Credential
$body = @{ email = $c.UserName; password = $c.GetNetworkCredential().Password } | ConvertTo-Json
$login = Invoke-RestMethod "$base/api/v1/auth/login" -Method Post -ContentType "application/json" -Body $body
(Invoke-RestMethod "$base/api/v1/auth/me" -Headers @{ Authorization = "Bearer $($login.data.token)" }).data
```

You are set up when the last command prints your profile with `role : ADMIN`.

`www-data` must be able to write to `storage/logs`. On a Linux host you may need to change the folder's ownership or permissions.

## Database

`bin/migrate.php` applies the files in `database/migrations/` in order and records them in the `migrations` table.

| Command (after `docker compose exec -u www-data web php /var/www/html/human-resource-management-system/`) | Effect |
|---|---|
| `bin/migrate.php` | apply what is pending |
| `bin/migrate.php --status` | list applied and pending migrations |
| `bin/migrate.php --rollback` | undo the last run; refused if it would delete records |
| `bin/migrate.php --rollback --force` | undo it anyway. **The records are lost.** |
| `bin/seed.php` | roles and default leave types (Annual, Sick, Unpaid) |
| `bin/seed.php --demo` | also sample departments, positions, a 2027 holiday group and holidays; no users |

Both seed commands can be repeated: they add what is missing by name and never change an existing record. Demo records that you delete are created again by the next `--demo`.

Migrating never drops or changes a table it did not create: it stops instead. To change the schema, add a new migration; never edit an applied one. MySQL commits each schema statement at once, so keep one change per migration. If a later statement of a file fails, its `down` statements are run and the file stays pending; the files before it stay applied. A run that is killed half way (power loss, closed container) is not cleaned up: check the tables against `--status`.

The tables are those of the ERD (`Role`, `User`, `Department`, `Position`, `HolidayGroup`, `Holiday`, `LeaveType`, `LeaveRequest`), with InnoDB and `utf8mb4_0900_as_ci` (letter case is ignored, accents are not). The application adds `Session`, `LoginAttempt` and `IntegrityLock`, plus `createdAt`/`updatedAt` on holidays and leave types.

To browse the data, connect a client to `127.0.0.1:3307`, database `hrms`. `docker compose down` keeps the data; `docker compose down -v` deletes it.

### Creating the databases

Nothing to do on a fresh installation: when the volume is first created, MySQL creates `hrms` for the application and `database/docker-init/` creates `hrms_test` for the tests. If `hrms_test` is missing, create it once with the root password from `.env`:

```bash
docker compose exec hrms-db mysql -uroot -p
```
```sql
CREATE DATABASE hrms_test;
GRANT ALL PRIVILEGES ON hrms_test.* TO '<DB_USERNAME>'@'%';
```

The application reads `DB_HOST`, `DB_PORT` (default 3306), `DB_NAME`, `DB_USERNAME` and `DB_PASSWORD`. `docker-compose.yml` sets the host and name, and takes the user and password from `.env`.

Data kept in JSON files by versions before the MySQL one is not imported.

### Configuration

The database variables above are required. The rest have defaults and can be set in `.env`.

| Variable | Default |
|---|---|
| `APP_TIMEZONE` | `Asia/Phnom_Penh` |
| `LOGIN_MAX_ATTEMPTS` | `5` |
| `LOGIN_WINDOW_SECONDS` | `900` |
| `LOGIN_LOCKOUT_SECONDS` | `900` |
| `CORS_ALLOWED_ORIGINS` | empty: no other origin (see [CORS](#cors)) |

Changing the timezone later changes the offset shown for stored times, not the stored values, so it shifts what they mean. Choose it before storing data.

## API docs (Swagger)

Open http://localhost:8090/human-resource-management-system/public/docs.html

1. Open **Sign in**, press **Try it out**, enter your email and password, then **Execute**.
2. Copy `data.token`, press **Authorize** and paste it.
3. Try any endpoint. Requests change the real data.

The page loads Swagger UI from a CDN, so it needs internet access. The description is `public/openapi.json`; update it with every new endpoint (a test compares it with the routes). Both are public, so remove them before a real deployment.

## Authentication

Sign in to get a token, then send it with every other request. Tokens last 24 hours.

The examples use Bash (Git Bash on Windows).

```bash
BASE=http://localhost:8090/human-resource-management-system/public

curl -X POST $BASE/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email": "admin@example.com", "password": "your-password"}'
```

```json
{"data": {"token": "<token>", "tokenType": "Bearer", "expiresAt": "<date>", "user": {}}}
```

(`user` holds the signed-in user's profile and role.)

```bash
curl $BASE/api/v1/auth/me -H "Authorization: Bearer <token>"
```

## CORS

A browser blocks a page from reading an API on another origin (scheme, host and port) unless the API allows it. To let your frontend in, add its origin to `.env`:

```
CORS_ALLOWED_ORIGINS=http://localhost:5173
```

It takes effect on the next request. Separate several origins with commas. Each must be exactly what the browser sends: `scheme://host:port`, lower-case, with no path or trailing slash, and without `:80` for http or `:443` for https. `http://localhost:5173` and `http://127.0.0.1:5173` are different origins. `*` and other patterns are not accepted: an invalid value makes every request answer 500, with the reason in `storage/logs/app.log`.

| | |
|---|---|
| Methods | `GET, POST, PUT, DELETE` |
| Request headers | `Authorization`, `Content-Type` |
| Readable response headers | `Retry-After`, besides the basic ones |
| Cookies | not allowed; the token goes in `Authorization` |
| Preflight (`OPTIONS`) | 204, no token needed, reusable for 10 minutes |

The headers are on error responses too, so the frontend can read the message of a 401, 422 or 429. A page served from the same origin as the API, such as Swagger UI, needs no setting.

To check what a browser would see:

```bash
curl -i -X OPTIONS http://localhost:8090/human-resource-management-system/public/api/v1/users \
  -H "Origin: http://localhost:5173" -H "Access-Control-Request-Method: GET"
```

CORS only restrains browsers. It does not stop `curl` or a script; authentication and permissions do that.

## API

Paths are relative to the base URL above. Every endpoint is under `/api/v1`; paths without a version answer 404.

| Method | Path | Who |
|---|---|---|
| GET | `/`, `/api/v1/health` | anyone |
| POST | `/api/v1/auth/login` | anyone |
| POST | `/api/v1/auth/logout` | signed in |
| GET | `/api/v1/auth/me` | signed in |
| GET | `/api/v1/roles`, `/api/v1/roles/{id}` | ADMIN, MANAGER |
| POST, PUT, DELETE | `/api/v1/roles[/{id}]` | ADMIN |
| GET | `/api/v1/departments`, `/api/v1/departments/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/departments[/{id}]` | ADMIN |
| GET | `/api/v1/positions`, `/api/v1/positions/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/positions[/{id}]` | ADMIN |
| GET | `/api/v1/holiday-groups`, `/api/v1/holiday-groups/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/holiday-groups[/{id}]` | ADMIN |
| GET | `/api/v1/holidays`, `/api/v1/holidays/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/holidays[/{id}]` | ADMIN |
| GET | `/api/v1/leave-types`, `/api/v1/leave-types/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/leave-types[/{id}]` | ADMIN |
| GET | `/api/v1/leave-requests`, `/api/v1/leave-requests/{id}` | signed in, scoped by role |
| POST | `/api/v1/leave-requests` | signed in |
| PUT | `/api/v1/leave-requests/{id}/cancel` | the requester |
| PUT | `/api/v1/leave-requests/{id}/approve`, `.../reject` | ADMIN, MANAGER |
| GET | `/api/v1/users` | ADMIN, MANAGER |
| GET | `/api/v1/users/{id}` | see below |
| POST, PUT, DELETE | `/api/v1/users[/{id}]` | ADMIN |

Reading users:

- **ADMIN** sees everyone.
- **MANAGER** sees their own profile, and basic details (no hire date) of the members of the department they manage.
- **EMPLOYEE** sees only their own profile.

### Versioning

A change that would break an existing client (removing or renaming a field, changing a type, a rule or a permission) goes into `/api/v2`, while `/api/v1` keeps behaving as before. In `routes/api.php`, add a second group next to `$v1`. Both versions use the same services; only what differs gets a new controller. Adding an endpoint or an optional field is not breaking and stays in v1.

### Request bodies

Send `Content-Type: application/json`. `PUT` replaces the whole resource, so omitted optional fields are reset. The one exception is a user's password, which is kept when omitted.

| Resource | Required | Optional |
|---|---|---|
| Role | `name` (max 20) | `description` (max 500) |
| Department | `name` | `managerId` |
| Position | `name`, `departmentId` | `description` (max 500 characters) |
| User | `name`, `email`, `password` (when creating), `roleId`, `departmentId`, `positionId`, `hireDate` (`YYYY-MM-DD`), `status` | `phone` |
| Holiday group | `name` (max 100), `year` (integer, four digits) | `description` (max 500) |
| Holiday | `holidayGroupId`, `name` (max 100), `fromDate`, `toDate` (`YYYY-MM-DD`) | `description` (max 500) |
| Leave type | `name` (max 100), `isPaid`, `requiresApproval` | `description` (max 500) |
| Leave request | `leaveTypeId`, `startDate`, `endDate` (`YYYY-MM-DD`), `reason` (max 500) | |

Passwords need at least 8 characters with a letter and a digit, and at most 72 bytes.

### Rules worth knowing

- `ADMIN`, `MANAGER` and `EMPLOYEE` carry the permissions. They cannot be renamed or deleted. An added role has none of its own: its users may do only what any signed-in user may.
- A role assigned to users cannot be deleted.
- `baseSalary` is not used. The column stays in the `User` table and is written as `0` for new users.
- A department manager must be an active user with the MANAGER role in that department. One user manages at most one department.
- While someone is assigned as a manager, they cannot be terminated, demoted, moved or deleted.
- A position that has users cannot move to another department.
- Terminated users cannot sign in.
- A holiday covers `fromDate` to `toDate`, both included; use the same date twice for one day. Past and future dates are allowed.
- The server calculates `numberOfDays` as calendar days, so weekends count. A value sent by the client is ignored.
- No two holidays may share a day, even in different groups.
- A holiday's `fromDate` must be in its group's year; `toDate` may run into the next year.
- A holiday group name is unique within its year. A group with holidays cannot be deleted or change its year.
- Leave type names are unique, ignoring letter case.
- `isPaid` and `requiresApproval` must be JSON `true` or `false` (not `"true"` or `1`). They are stored settings only: there is no payroll, balance or approval behaviour yet.
- At least one ACTIVE ADMIN always remains: demoting, deactivating or deleting the last one is refused.

### Holidays and leave types

Create a group first with `POST /api/v1/holiday-groups`:

```json
{"name": "Public Holidays 2027", "year": 2027}
```

Text is trimmed, and a blank `description` is stored as `null`. The server sets `id`, `createdAt` and `updatedAt`.

`POST /api/v1/holidays` with an ADMIN token:

```json
{"holidayGroupId": 1, "name": "Khmer New Year", "fromDate": "2027-04-14", "toDate": "2027-04-16"}
```

answers 201:

```json
{"data": {"id": 1, "holidayGroupId": 1, "name": "Khmer New Year", "fromDate": "2027-04-14", "toDate": "2027-04-16", "numberOfDays": 3, "description": null, "createdAt": "2026-12-26T09:00:00+07:00", "updatedAt": "2026-12-26T09:00:00+07:00"}}
```

`POST /api/v1/leave-types`:

```json
{"name": "Unpaid Leave", "isPaid": false, "requiresApproval": true}
```

answers 201:

```json
{"data": {"id": 1, "name": "Unpaid Leave", "description": null, "isPaid": false, "requiresApproval": true, "createdAt": "2026-12-26T09:00:00+07:00", "updatedAt": "2026-12-26T09:00:00+07:00"}}
```

A name that is already used, or dates that overlap, answer 409:

```json
{"error": {"message": "These dates overlap the holiday with id 1."}}
```

### Leave requests

`POST /api/v1/leave-requests` for the signed-in user:

```json
{"leaveTypeId": 1, "startDate": "2027-05-07", "endDate": "2027-05-10", "reason": "Family trip"}
```

answers 201. Friday to Monday is two working days:

```json
{"data": {"id": 1, "userId": 3, "leaveTypeId": 1, "startDate": "2027-05-07", "endDate": "2027-05-10", "totalDays": 2, "reason": "Family trip", "status": "PENDING", "approveBy": null, "approveAt": null}}
```

**Workflow.** `PENDING` becomes `APPROVED`, `REJECTED` or `CANCELLED`. Those are final; a second decision answers 409. `approve`, `reject` and `cancel` take no body.

**Working days.** `totalDays` counts the days from `startDate` to `endDate`, both included, except Saturdays, Sundays and public holidays of any holiday group. A holiday on a weekend is not subtracted twice. The server calculates it once, when the request is made; later holiday changes do not alter it.

**Who may do what.**

| | ADMIN | MANAGER | EMPLOYEE |
|---|---|---|---|
| Create | own | own | own |
| View | all | own and department | own |
| Approve, reject | anyone's but their own | department, not their own | no |
| Cancel | own | own | own |

"Department" means the department whose `managerId` is the manager, and whose member the requester is now.

**Other rules** (not defined by the ERD):

- A period with no working days is refused, as is one longer than 366 days.
- Pending and approved requests of one employee may not overlap. Rejected and cancelled ones free their dates.
- Past dates are allowed, for example for sick leave reported afterwards.
- A manager's own request can only be decided by an ADMIN. An only ADMIN's own request cannot be decided.
- `requiresApproval` on the leave type is not used yet: every request starts as `PENDING`.
- There are no leave balances or entitlements.
- A leave type, or a user, that a leave request refers to cannot be deleted.

### Responses

Success:

```json
{"data": {}}
```

Error:

```json
{"error": {"message": "Validation failed.", "fields": {"email": "..."}}}
```

`fields` appears only when specific inputs are at fault.

| Status | Meaning |
|---|---|
| 200, 201, 204 | Success |
| 400 | Malformed JSON |
| 401 | Missing, invalid or expired token, or wrong login details |
| 403 | Signed in, but not allowed |
| 404 | Not found |
| 405 | Method not allowed |
| 409 | Conflicts with existing data |
| 413 | Body is over 64 KiB |
| 415 | Body is not JSON |
| 422 | Invalid input |
| 429 | Too many failed logins; wait `Retry-After` seconds |
| 500 | Server error; details are in `storage/logs/app.log` |

## Security

**Login limit.** After 5 failed attempts within 15 minutes for one email from one IP address, sign-in answers 429 for 15 minutes. Counts are kept in the `LoginAttempt` table, keyed by a hash. To lift a lockout early, delete its rows; this resets everyone's count.

The address is the connecting one (`REMOTE_ADDR`); `X-Forwarded-For` is ignored. Under Docker Desktop every client on the host arrives as the same gateway address, so there the limit works per email, and anyone who knows an email can lock that account for 15 minutes.

**Before using this over an untrusted network:**

- Serve it over HTTPS only. Passwords and tokens are readable over plain HTTP.
- Behind a reverse proxy, decide which proxy to trust for the client address; otherwise all users share one.
- Do not publish the MySQL port, and remove `public/docs.html`, `docs.js` and `openapi.json`.

## Future considerations

**Asynchronous processing** is not used. PHP has no `async`/`await`, and each request here runs on its own Apache process, doing short database queries. It becomes worth considering when a request has to wait on something slow or remote: several external APIs at once (`curl_multi` is enough), or email and report generation (a queue with a separate worker process).

## Project structure

```
public/        index.php (the only entry point) and .htaccess
bin/           command-line setup scripts
bootstrap/     autoloader, error handling, configuration, routes
config/        application settings
routes/        route table (api.php)
src/Core/      router, request, responses, validation, storage
src/Middleware/ authentication and authorization
src/Modules/   one folder per feature (controllers and services)
database/      migrations and the test database script
storage/       logs (not committed, not web-accessible)
tests/         test runner and tests
```

A request goes through `public/index.php`, the router, the middleware, a controller, a service and a repository. Controllers only translate HTTP. Business rules live in services, and services use `RepositoryInterface`, which is why storage moved from JSON files to MySQL without rewriting them.

A write that depends on a check (no overlap, last administrator, record still referenced) runs in one transaction that first locks the single `IntegrityLock` row. Such writes happen one at a time, and a failure rolls all of it back.

## Tests

```bash
docker compose exec web php /var/www/html/human-resource-management-system/tests/run.php
```

The tests use a small built-in runner. They run on a second database, `hrms_test`, which is **emptied** before each test; a database whose name does not end in `_test` is never emptied. It is created together with the volume. The containers must be running, because some tests call Apache, and `hrms` must be migrated. A full run takes about two minutes.

The tests that send real HTTP requests to Apache reach `hrms` but write nothing; the one that needs to write starts its own server on `hrms_test`.

## Troubleshooting

```bash
docker compose logs -f web
```

Application errors are written to `storage/logs/app.log`.
