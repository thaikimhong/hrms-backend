<?php

declare(strict_types=1);

namespace App\Modules\Holiday\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\Holiday\Services\HolidayService;

/** Translates between HTTP and HolidayService. One method per endpoint. */
final class HolidayController
{
    public function __construct(private readonly HolidayService $holidays)
    {
    }

    /** GET /api/v1/holidays -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->holidays->list());
    }

    /** GET /api/v1/holidays/{id} -> 200, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->holidays->get($this->id($request)));
    }

    /** POST /api/v1/holidays {holidayGroupId, name, fromDate, toDate, description?} -> 201, 400, 409, 413, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->holidays->create($request->json()), 201);
    }

    /** PUT /api/v1/holidays/{id} {holidayGroupId, name, fromDate, toDate, description?} -> 200, 400, 404, 409, 413, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->holidays->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/holidays/{id} -> 204, 404 */
    public function destroy(Request $request): JsonResponse
    {
        $this->holidays->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Holiday not found.');
    }
}
