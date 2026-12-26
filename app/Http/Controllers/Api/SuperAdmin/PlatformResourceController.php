<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Platform\FeatureFlagService;
use App\Services\Platform\QuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformResourceController extends Controller
{
    public function __construct(
        private readonly QuotaService $quotas,
        private readonly FeatureFlagService $flags,
    ) {}

    public function overview(): JsonResponse
    {
        $tenants = Tenant::assigned()->orderBy('id')->get()->map(fn (Tenant $tenant) => $this->tenantReport($tenant))->all();

        return ApiResponse::item([
            'generated_at' => now()->toIso8601String(),
            'tenants' => $tenants,
        ]);
    }

    private function tenantReport(Tenant $tenant): array
    {
        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->store_name ?? $tenant->id,
                'status' => $tenant->status,
            ],
            'report' => $this->quotas->report($tenant),
        ];
    }

    public function forTenant(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        return ApiResponse::item($this->tenantReport($tenant));
    }

    public function updateLimits(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'limits' => 'required_without:reset|array',
            'reset' => 'required_without:limits|array',
            'reset.*' => 'required|string|distinct',
            'reason' => 'nullable|string|max:500',
        ]);

        $tenant = Tenant::assigned()->findOrFail($id);
        $report = $this->quotas->setOverride($tenant, $validated['limits'] ?? [], $request->user(), $validated['reason'] ?? null, $validated['reset'] ?? []);

        return ApiResponse::entity($report, 'Tenant resource limits updated.');
    }

    public function tenantFlags(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        return ApiResponse::item(['flags' => $this->flags->tenantOverrides($tenant)]);
    }

    public function updateTenantFlags(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'overrides' => 'required|array',
            'overrides.*' => 'boolean',
            'reason' => 'nullable|string|max:500',
        ]);

        $tenant = Tenant::assigned()->findOrFail($id);
        $flags = $this->flags->setTenantOverrides($tenant, $validated['overrides'], $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity(['flags' => $flags], 'Tenant feature flags updated.');
    }

    public function adminFlags(Request $request): JsonResponse
    {
        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;

        return ApiResponse::item([
            'flags' => $this->flags->allForTenant($tenant),
        ]);
    }
}
