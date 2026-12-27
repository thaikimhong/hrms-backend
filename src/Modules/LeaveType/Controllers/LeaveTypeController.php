<?php

declare(strict_types=1);

namespace App\Modules\LeaveType\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\LeaveType\Services\LeaveTypeService;

/** Translates between HTTP and LeaveTypeService. One method per endpoint. */
final class LeaveTypeController
{
    public function __construct(private readonly LeaveTypeService $leaveTypes)
    {
    }

    /** GET /api/v1/leave-types -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->leaveTypes->list());
    }

    /** GET /api/v1/leave-types/{id} -> 200, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->leaveTypes->get($this->id($request)));
    }

    /** POST /api/v1/leave-types {name, isPaid, requiresApproval, description?} -> 201, 400, 409, 413, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->leaveTypes->create($request->json()), 201);
    }

    /** PUT /api/v1/leave-types/{id} {name, isPaid, requiresApproval, description?} -> 200, 400, 404, 409, 413, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->leaveTypes->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/leave-types/{id} -> 204, 404 */
    public function destroy(Request $request): JsonResponse
    {
        $this->leaveTypes->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Leave type not found.');
    }
}
