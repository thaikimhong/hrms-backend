<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Router;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\AuthorizationMiddleware;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Auth\Services\LoginThrottle;
use App\Modules\Auth\Services\SessionService;
use App\Modules\Department\Controllers\DepartmentController;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Holiday\Controllers\HolidayController;
use App\Modules\Holiday\Services\HolidayService;
use App\Modules\HolidayGroup\Controllers\HolidayGroupController;
use App\Modules\HolidayGroup\Services\HolidayGroupService;
use App\Modules\LeaveRequest\Controllers\LeaveRequestController;
use App\Modules\LeaveRequest\Services\LeaveRequestService;
use App\Modules\LeaveType\Controllers\LeaveTypeController;
use App\Modules\LeaveType\Services\LeaveTypeService;
use App\Modules\Position\Controllers\PositionController;
use App\Modules\Position\Services\PositionService;
use App\Modules\Repositories;
use App\Modules\Role\Controllers\RoleController;
use App\Modules\Role\Role;
use App\Modules\Role\Services\RoleService;
use App\Modules\User\Controllers\UserController;
use App\Modules\User\Services\UserService;

// Paths are relative to public/. Every handler returns a JsonResponse.
// $authentication is replaced only by tests of the modules themselves.
// $loginLimit holds LoginThrottle settings; its defaults apply to what is left out.
return static function (
    Router $router,
    Repositories $repositories,
    ?Middleware $authentication = null,
    array $loginLimit = [],
): void {
    $sessions = new SessionService($repositories->sessions());
    $authService = new AuthService(
        $repositories->users(),
        $repositories->roles(),
        $sessions,
        $repositories->integrityLock(),
        new LoginThrottle($repositories->loginAttempts(), $repositories->integrityLock(), ...$loginLimit),
    );
    $auth = new AuthController($authService);

    $departments = new DepartmentController(new DepartmentService(
        $repositories->departments(),
        $repositories->positions(),
        $repositories->users(),
        $repositories->roles(),
        $repositories->integrityLock(),
    ));
    $positions = new PositionController(new PositionService(
        $repositories->positions(),
        $repositories->departments(),
        $repositories->users(),
        $repositories->integrityLock(),
    ));
    $users = new UserController(new UserService(
        $repositories->users(),
        $repositories->roles(),
        $repositories->departments(),
        $repositories->positions(),
        $sessions,
        $repositories->integrityLock(),
        $repositories->leaveRequests(),
    ));

    $roles = new RoleController(new RoleService(
        $repositories->roles(),
        $repositories->users(),
        $repositories->integrityLock(),
    ));

    $holidayGroups = new HolidayGroupController(new HolidayGroupService(
        $repositories->holidayGroups(),
        $repositories->holidays(),
        $repositories->integrityLock(),
    ));
    $holidays = new HolidayController(new HolidayService(
        $repositories->holidays(),
        $repositories->holidayGroups(),
        $repositories->integrityLock(),
    ));
    $leaveTypes = new LeaveTypeController(new LeaveTypeService(
        $repositories->leaveTypes(),
        $repositories->integrityLock(),
        $repositories->leaveRequests(),
    ));
    $leaveRequests = new LeaveRequestController(new LeaveRequestService(
        $repositories->leaveRequests(),
        $repositories->users(),
        $repositories->departments(),
        $repositories->leaveTypes(),
        $repositories->holidays(),
        $repositories->integrityLock(),
    ));

    $authentication ??= new AuthenticationMiddleware($authService);
    $adminOnly = new AuthorizationMiddleware(Role::ADMIN);
    $adminOrManager = new AuthorizationMiddleware(Role::ADMIN, Role::MANAGER);

    // Public: this route, and health and login below. Everything else goes inside
    // the protected group.
    $router->get('/', static fn (Request $request): JsonResponse => JsonResponse::success([
        'name' => 'HRMS API',
    ]));

    // Version 1. A breaking change goes into a new '/api/v2' group, which can reuse
    // the controllers above; the v1 routes stay as they are.
    $v1 = static function (Router $router) use ($authentication, $auth, $departments, $positions, $users, $roles, $holidayGroups, $holidays, $leaveTypes, $leaveRequests, $adminOnly, $adminOrManager): void {
        $router->get('/health', static fn (Request $request): JsonResponse => JsonResponse::success([
            'status' => 'ok',
            'time' => date(DATE_ATOM),
        ]));
        $router->post('/auth/login', $auth->login(...));

        // Request and response details are on each controller method.
        $router->group('', static function (Router $router) use ($auth, $departments, $positions, $users, $roles, $holidayGroups, $holidays, $leaveTypes, $leaveRequests, $adminOnly, $adminOrManager): void {
            $router->post('/auth/logout', $auth->logout(...));
            $router->get('/auth/me', $auth->me(...));

            $router->group('/roles', static function (Router $router) use ($roles, $adminOnly, $adminOrManager): void {
                $router->get('/', $roles->index(...), [$adminOrManager]);
                $router->get('/{id}', $roles->show(...), [$adminOrManager]);
                $router->post('/', $roles->store(...), [$adminOnly]);
                $router->put('/{id}', $roles->update(...), [$adminOnly]);
                $router->delete('/{id}', $roles->destroy(...), [$adminOnly]);
            });

            $router->group('/departments', static function (Router $router) use ($departments, $adminOnly): void {
                $router->get('/', $departments->index(...));
                $router->get('/{id}', $departments->show(...));
                $router->post('/', $departments->store(...), [$adminOnly]);
                $router->put('/{id}', $departments->update(...), [$adminOnly]);
                $router->delete('/{id}', $departments->destroy(...), [$adminOnly]);
            });

            $router->group('/positions', static function (Router $router) use ($positions, $adminOnly): void {
                $router->get('/', $positions->index(...));
                $router->get('/{id}', $positions->show(...));
                $router->post('/', $positions->store(...), [$adminOnly]);
                $router->put('/{id}', $positions->update(...), [$adminOnly]);
                $router->delete('/{id}', $positions->destroy(...), [$adminOnly]);
            });

            $router->group('/holiday-groups', static function (Router $router) use ($holidayGroups, $adminOnly): void {
                $router->get('/', $holidayGroups->index(...));
                $router->get('/{id}', $holidayGroups->show(...));
                $router->post('/', $holidayGroups->store(...), [$adminOnly]);
                $router->put('/{id}', $holidayGroups->update(...), [$adminOnly]);
                $router->delete('/{id}', $holidayGroups->destroy(...), [$adminOnly]);
            });

            $router->group('/holidays', static function (Router $router) use ($holidays, $adminOnly): void {
                $router->get('/', $holidays->index(...));
                $router->get('/{id}', $holidays->show(...));
                $router->post('/', $holidays->store(...), [$adminOnly]);
                $router->put('/{id}', $holidays->update(...), [$adminOnly]);
                $router->delete('/{id}', $holidays->destroy(...), [$adminOnly]);
            });

            $router->group('/leave-types', static function (Router $router) use ($leaveTypes, $adminOnly): void {
                $router->get('/', $leaveTypes->index(...));
                $router->get('/{id}', $leaveTypes->show(...));
                $router->post('/', $leaveTypes->store(...), [$adminOnly]);
                $router->put('/{id}', $leaveTypes->update(...), [$adminOnly]);
                $router->delete('/{id}', $leaveTypes->destroy(...), [$adminOnly]);
            });

            // Whose requests each role may see or decide is checked in LeaveRequestService.
            $router->group('/leave-requests', static function (Router $router) use ($leaveRequests, $adminOrManager): void {
                $router->get('/', $leaveRequests->index(...));
                $router->get('/{id}', $leaveRequests->show(...));
                $router->post('/', $leaveRequests->store(...));
                $router->put('/{id}/approve', $leaveRequests->approve(...), [$adminOrManager]);
                $router->put('/{id}/reject', $leaveRequests->reject(...), [$adminOrManager]);
                $router->put('/{id}/cancel', $leaveRequests->cancel(...));
            });

            // Which users an ADMIN, MANAGER or EMPLOYEE may read is decided in UserService.
            $router->group('/users', static function (Router $router) use ($users, $adminOnly, $adminOrManager): void {
                $router->get('/', $users->index(...), [$adminOrManager]);
                $router->get('/{id}', $users->show(...));
                $router->post('/', $users->store(...), [$adminOnly]);
                $router->put('/{id}', $users->update(...), [$adminOnly]);
                $router->delete('/{id}', $users->destroy(...), [$adminOnly]);
            });
        }, [$authentication]);
    };

    $router->group('/api/v1', $v1);
};
