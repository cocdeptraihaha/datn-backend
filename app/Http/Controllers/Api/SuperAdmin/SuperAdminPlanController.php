<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StorePlanRequest;
use App\Http\Requests\SuperAdmin\UpdatePlanRequest;
use App\Http\Resources\PlanResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SuperAdminPlanController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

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
        $plan->update($request->validated());

        $this->audit->record($request->user(), 'plan.updated', 'plan', $plan->id, 'success', null, [
            'before' => $before,
            'after' => $plan->fresh()->only(['name', 'slug', 'price', 'interval', 'trial_days', 'limits', 'features', 'is_active']),
        ]);

        return ApiResponse::entity(PlanResource::make($plan->fresh()->loadCount('subscriptions')), 'SaaS Plan updated successfully.');
    }

    public function destroy(Request $request, Plan $plan): JsonResponse
    {
        if ($plan->subscriptions()->where('status', 'active')->exists()) {
            return response()->json([
                'message' => 'Cannot delete plan with active subscriptions. Deactivate it instead.',
            ], 422);
        }

        $hadHistory = $plan->subscriptions()->exists();

        if ($hadHistory) {
            // Plan đã có lịch sử subscription: chỉ soft-delete để giữ lịch sử.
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
