<?php

declare(strict_types=1);

namespace App\Modules\LeaveRequest\Controllers;

use App\Core\Auth\AuthenticatedUser;
use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\LeaveRequest\Services\LeaveRequestService;

/** Translates between HTTP and LeaveRequestService. One method per endpoint. */
final class LeaveRequestController
{
    public function __construct(private readonly LeaveRequestService $requests)
    {
    }

    /** GET /api/v1/leave-requests -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->list(AuthenticatedUser::of($request)));
    }

    /** GET /api/v1/leave-requests/{id} -> 200, 403, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->get(AuthenticatedUser::of($request), $this->id($request)));
    }

    /** POST /api/v1/leave-requests {leaveTypeId, startDate, endDate, reason} -> 201, 400, 409, 413, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->create(AuthenticatedUser::of($request), $request->json()), 201);
    }

    /** POST /api/v1/leave-requests/{id}/approve -> 200, 403, 404, 409 */
    public function approve(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->approve(AuthenticatedUser::of($request), $this->id($request)));
    }

    /** POST /api/v1/leave-requests/{id}/reject -> 200, 403, 404, 409 */
    public function reject(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->reject(AuthenticatedUser::of($request), $this->id($request)));
    }

    /** POST /api/v1/leave-requests/{id}/cancel -> 200, 403, 404, 409 */
    public function cancel(Request $request): JsonResponse
    {
        return JsonResponse::success($this->requests->cancel(AuthenticatedUser::of($request), $this->id($request)));
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Leave request not found.');
    }
}
