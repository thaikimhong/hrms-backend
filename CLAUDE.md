# CLAUDE.md

Backend-only HRMS REST API in raw PHP 8.3, ExpressJS/NestJS-inspired. The owner is learning how backends work: prefer small, readable code. See `README.md` for endpoints and setup.

## Rules

- **Git belongs to the owner.** Only read (`status`, `diff`, `log`). Never branch, commit, push, pull, reset, rebase, stash or discard changes.
- One authorized phase at a time: implement, document in `public/openapi.json`, test, report, wait for review.
- No UI or HTML (the frontend is separate). No Composer or dependencies without approval.
- Spec and ERD: `.claude/SKILL/project.md`. Do not change the ERD.
- The project runs on its own `Dockerfile` and `docker-compose.yml`. The parent stack (`../../`, port 8081, database `mysqldb`) is separate: do not edit it or touch its data.
- Never change an applied migration; add a new one. Never `docker compose down -v` without permission.

## Commands

Run `docker compose` commands from the project folder; `APP` is `/var/www/html/human-resource-management-system`.

- Start / stop / logs: `docker compose up -d --build`, `docker compose down`, `docker compose logs -f web` (app errors: `storage/logs/app.log`)
- Migrate / status: `docker compose exec -u www-data web php APP/bin/migrate.php [--status]`
- Tests (~2 min, on `hrms_test`): `docker compose exec web php APP/tests/run.php`
- Syntax check: `docker compose exec web php -l APP/public/index.php`
- Seed roles and leave types (`--demo` for sample data), create first ADMIN: `docker compose exec -u www-data web php APP/bin/seed.php` (or `APP/bin/create-admin.php`)
- Base URL: http://localhost:8090/human-resource-management-system/public (Swagger UI at `/docs.html`)

## Environment constraints

- Apache's docroot is the parent of the project folder. Root `.htaccess` denies all; only `public/.htaccess` grants. Never add another grant.
- No `mod_rewrite`: routing uses `FallbackResource`, which hardcodes the URL prefix. No `php.ini`: the app sets error settings.
- MySQL 8.4: service `hrms-db` (host port 3307); `DB_*` variables are set on `web`. PDO only, prepared statements.

## Architecture

`public/index.php` → `bootstrap/app.php` → `routes/api.php` → middleware → controller → service → repository

- `src/Core/` plumbing (`Auth/`, `Database/`, `Storage/`, `Validation/`); `src/Middleware/` auth; `src/Modules/<Name>/{Controllers,Services}`; `database/migrations/` schema.
- Build repositories only via `App\Modules\Repositories`. Services depend on `RepositoryInterface`.
- Controllers only translate HTTP; business rules go in services. Each controller method has a one-line route/status comment (for OpenAPI).

## Conventions

- `declare(strict_types=1);`, no closing `?>`, PSR-12, `final` classes, `App\` → `src/`, one class per file, case-exact names.
- Read input via `Request`, settings via `Env`/`config/`. Return `JsonResponse` (`{"data":…}` / `{"error":{"message":…}}`).
- Validate with `Validator::validate()` and pass on only its return value. Regexes live in `Validation\Patterns` (`Rule::regex()`).
- Services throw domain exceptions; only `ErrorHandler::toResponse()` maps them to statuses.
- Routes: `get/post/put/patch/delete`, `{name}` params, `group($prefix, $routes, $middleware)`.

## Data integrity

- Records are flat with a database-assigned integer `id` (ids may skip). Column types and unique index names are declared in `Repositories`.
- Uniqueness is a unique index in a migration plus its `unique:` entry, never `findAll()`. Conditional changes use `updateIfMatches()`.
- Writes that add, move or delete referenced records, or store a reference, run inside `integrityLock()->run()` with their check. The lock is a transaction holding the `IntegrityLock` row: it commits on return and rolls back on any exception. Keep it short, with no DDL inside.

## Security

- API routes live under `/api/v1` (a breaking change goes to a new `/api/v2`). New routes go in the protected group; writes get `[$adminOnly]`. Public only: `GET /`, `GET /api/v1/health`, `POST /api/v1/auth/login`.
- CORS (`Core\Cors`) runs in `public/index.php` before routing; exact origins from `CORS_ALLOWED_ORIGINS`, never `*`, no credentials. A new HTTP method must be added to `Cors::METHODS`.
- Enforce ownership and department limits in services too.
- At least one ACTIVE ADMIN must remain (`UserService`, inside the integrity lock). Login attempts are counted before the password check (`LoginThrottle`); never trust `X-Forwarded-For`.
- Store only SHA-256 token hashes. Never log passwords or tokens, or return password hashes.

## Business decisions

- PUT replaces the whole resource (omitted optional fields reset; an omitted password is kept).
- A user manages at most one department and belongs to it. A manager is ACTIVE with the MANAGER role; while assigned they cannot be terminated, demoted, moved or deleted.
- A position with users cannot change department. Description max 500.
- ACTIVE and PROBATION can sign in; TERMINATED cannot. Tokens last 24 h.
- A MANAGER sees basic fields (no hire date) of the department they manage.
- `baseSalary` is not used: the column stays, is never read or updated, and new users get `0` (`Repositories::users()`).
- `ADMIN`, `MANAGER`, `EMPLOYEE` cannot be renamed or deleted; an added role has no permissions of its own. A role in use cannot be deleted.
- The ERD is the source of truth. Holidays belong to a holiday group and cover `fromDate`–`toDate`; `numberOfDays` is inclusive calendar days, set by the server.
- Holidays never share a day, across all groups. `fromDate` is in the group's year. A group with holidays cannot be deleted or change year. Group names are unique per year.
- Leave type names are unique ignoring case. `isPaid` and `requiresApproval` are stored settings only.
- Holiday writes check overlap with `findAll()`, so they must stay inside the integrity lock.
- Holidays and leave types carry `createdAt`/`updatedAt` (`DATE_ATOM`), set by their service.

- Leave: `PENDING` → `APPROVED`/`REJECTED`/`CANCELLED`, all final. Only the requester cancels, only while pending. ADMIN decides any request, a MANAGER their department's, nobody their own.
- `totalDays` excludes Saturdays, Sundays and holidays of every group, and is fixed at creation. Pending and approved requests of a user cannot overlap. Max 366 days; `reason` required.
- Users and leave types referred to by a leave request cannot be deleted.

## Tests

Own runner (`test`, `assertSame`, `assertHttpError`). Use `api()` (emptied `hrms_test`; fake ADMIN unless `realAuthentication: true`). Shared helpers go in `tests/support/helpers.php` (files load alphabetically). `HttpTest.php` hits Apache, which serves `hrms`: those requests must write nothing. A writing HTTP test uses `withTestServer()`.

## Progress

Phases 1–16 done: core, routing, storage, validation, departments, positions, users and roles, authentication and RBAC, API v1 and OpenAPI, setup scripts, login rate limiting, last-admin protection, holidays and leave types, holiday groups and multi-day holidays, leave requests, MySQL with migrations and seeders, removal of the JSON storage, CORS.

Not started: leave balances, global middleware.
