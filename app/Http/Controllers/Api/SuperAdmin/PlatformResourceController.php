<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Platform\FeatureFlagService;
use App\Services\Platform\QuotaService;
use App\Services\Platform\ResourceOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformResourceController extends Controller
{
    public function __construct(
        private readonly QuotaService $quotas,
        private readonly FeatureFlagService $flags,
        private readonly ResourceOverviewService $overview,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $hasParameters = $request->query->has('page')
            || $request->query->has('per_page')
            || $request->query->has('search')
            || $request->query->has('status')
            || $request->query->has('refresh');

        if (! $hasParameters) {
            return ApiResponse::item($this->overview->legacy());
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['over', 'near', 'ok', 'invalid', 'unknown'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'refresh' => ['nullable', 'boolean'],
        ]);

        return ApiResponse::item($this->overview->paginated(
            $request->user(),
            $validated['search'] ?? null,
            $validated['status'] ?? null,
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 10),
            $request->boolean('refresh'),
        ));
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
        $this->overview->forget($tenant);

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
