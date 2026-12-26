<?php

declare(strict_types=1);

namespace App\Modules\HolidayGroup\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\HolidayGroup\Services\HolidayGroupService;

/** Translates between HTTP and HolidayGroupService. One method per endpoint. */
final class HolidayGroupController
{
    public function __construct(private readonly HolidayGroupService $groups)
    {
    }

    /** GET /api/v1/holiday-groups -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->groups->list());
    }

    /** GET /api/v1/holiday-groups/{id} -> 200, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->groups->get($this->id($request)));
    }

    /** POST /api/v1/holiday-groups {name, year, description?} -> 201, 400, 409, 413, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->groups->create($request->json()), 201);
    }

    /** PUT /api/v1/holiday-groups/{id} {name, year, description?} -> 200, 400, 404, 409, 413, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->groups->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/holiday-groups/{id} -> 204, 404, 409 */
    public function destroy(Request $request): JsonResponse
    {
        $this->groups->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Holiday group not found.');
    }
}
