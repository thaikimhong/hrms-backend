<?php

declare(strict_types=1);

namespace App\Modules\Role\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\Role\Services\RoleService;

/** Translates between HTTP and RoleService. One method per endpoint. */
final class RoleController
{
    public function __construct(private readonly RoleService $roles)
    {
    }

    /** GET /api/v1/roles -> 200, 403 (ADMIN, MANAGER) */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->roles->list());
    }

    /** GET /api/v1/roles/{id} -> 200, 403, 404 (ADMIN, MANAGER) */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->roles->get($this->id($request)));
    }

    /** POST /api/v1/roles {name, description?} -> 201, 400, 409, 413, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->roles->create($request->json()), 201);
    }

    /** PUT /api/v1/roles/{id} {name, description?} -> 200, 400, 404, 409, 413, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->roles->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/roles/{id} -> 204, 404, 409 */
    public function destroy(Request $request): JsonResponse
    {
        $this->roles->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Role not found.');
    }
}
