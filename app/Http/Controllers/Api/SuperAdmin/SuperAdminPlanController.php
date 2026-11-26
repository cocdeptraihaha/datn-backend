<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StorePlanRequest;
use App\Http\Requests\SuperAdmin\UpdatePlanRequest;
use App\Http\Resources\PlanResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class SuperAdminPlanController extends Controller
{
    public function index(): JsonResponse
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

        return ApiResponse::entity(PlanResource::make($plan), 'SaaS Plan created successfully.', [], 201);
    }

    public function show(Plan $plan): JsonResponse
    {
        return ApiResponse::item(PlanResource::make($plan->loadCount('subscriptions')));
    }

    public function update(UpdatePlanRequest $request, Plan $plan): JsonResponse
    {
        $plan->update($request->validated());

        return ApiResponse::entity(PlanResource::make($plan), 'SaaS Plan updated successfully.');
    }

    public function destroy(Plan $plan): JsonResponse
    {
        if ($plan->subscriptions()->where('status', 'active')->exists()) {
            return response()->json([
                'message' => 'Cannot delete plan with active subscriptions. Deactivate it instead.',
            ], 422);
        }

        $plan->delete();

        return response()->json([
            'message' => 'SaaS Plan deleted successfully.',
        ]);
    }
}
