<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Platform\PaymentMonitoringService;
use Illuminate\Http\JsonResponse;

class PaymentMonitoringController extends Controller
{
    public function __construct(private readonly PaymentMonitoringService $monitoring) {}

    public function index(): JsonResponse
    {
        return ApiResponse::item($this->monitoring->overview());
    }

    public function show(string $tenantId): JsonResponse
    {
        $tenant = Tenant::query()->findOrFail($tenantId);

        return ApiResponse::item($this->monitoring->forTenant($tenant));
    }
}
