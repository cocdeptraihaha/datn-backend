<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StorePlanRequest;
use App\Http\Requests\SuperAdmin\UpdatePlanRequest;
use App\Http\Resources\PlanResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlanEntitlementConfig;
use App\Services\Platform\ResourceOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SuperAdminPlanController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ResourceOverviewService $overview,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $plans = Plan::withCount('subscriptions')->orderBy('price', 'asc')->get();

        return ApiResponse::collection(PlanResource::collection($plans)->resolve());
    }

    public function store(StorePlanRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $validated['limits'] = PlanEntitlementConfig::limits($validated['limits'] ?? null, creating: true);
        $validated['features'] = PlanEntitlementConfig::features($validated['features'] ?? null);
        $plan = Plan::create($validated);

        $this->audit->record($request->user(), 'plan.created', 'plan', $plan->id, 'success', null, [
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price' => (string) $plan->price,
            'interval' => $plan->interval,
            'trial_days' => (int) $plan->trial_days,
        ]);

        return ApiResponse::entity(PlanResource::make($plan), 'SaaS Plan created successfully.', [], 201);
    }

    public function show(Plan $plan): JsonResponse
    {
        return ApiResponse::item(PlanResource::make($plan->loadCount('subscriptions')));
    }

    public function update(UpdatePlanRequest $request, Plan $plan): JsonResponse
    {
        $before = $plan->only(['name', 'slug', 'price', 'interval', 'trial_days', 'limits', 'features', 'is_active']);
        $validated = $request->validated();
        if (array_key_exists('limits', $validated)) {
            $validated['limits'] = PlanEntitlementConfig::limits($validated['limits'], is_array($plan->limits) ? $plan->limits : []);
        }
        if (array_key_exists('features', $validated)) {
            $validated['features'] = PlanEntitlementConfig::features($validated['features'], is_array($plan->features) ? $plan->features : []);
        }
        $plan->update($validated);
        if ($plan->wasChanged('limits')) {
            $this->forgetAffectedTenantReports($plan);
        }

        $this->audit->record($request->user(), 'plan.updated', 'plan', $plan->id, 'success', null, [
            'before' => $before,
            'after' => $plan->fresh()->only(['name', 'slug', 'price', 'interval', 'trial_days', 'limits', 'features', 'is_active']),
        ]);

        return ApiResponse::entity(PlanResource::make($plan->fresh()->loadCount('subscriptions')), 'SaaS Plan updated successfully.');
    }

    private function forgetAffectedTenantReports(Plan $plan): void
    {
        $latestIds = Subscription::query()
            ->selectRaw('MAX(id)')
            ->whereNotNull('tenant_id')
            ->groupBy('tenant_id');

        $subscriptions = Subscription::query()
            ->select('tenant_id')
            ->where('plan_id', $plan->id)
            ->whereNotNull('tenant_id')
            ->whereIn('id', $latestIds)
            ->cursor();

        foreach ($subscriptions as $subscription) {
            $this->overview->forget((string) $subscription->tenant_id);
        }
    }

    public function destroy(Request $request, Plan $plan): JsonResponse
    {
        if ($plan->subscriptions()->whereIn('status', ['active', 'trialing'])->exists()) {
            return response()->json([
                'message' => 'Không thể xóa gói đang có đăng ký hoạt động hoặc dùng thử; hãy ngừng bán gói thay vì xóa.',
            ], 422);
        }

        $hadHistory = $plan->subscriptions()->exists();

        if ($hadHistory) {
            $plan->forceFill(['is_active' => false])->save();
            $plan->delete();
        } else {
            $plan->delete();
        }

        $this->audit->record($request->user(), 'plan.deleted', 'plan', $plan->id, 'success', null, [
            'slug' => $plan->slug,
            'soft_deleted_with_history' => $hadHistory,
        ]);

        return response()->json([
            'message' => 'SaaS Plan deleted successfully.',
        ]);
    }
}
