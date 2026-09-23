<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SuperAdminPlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::withCount('subscriptions')->orderBy('price', 'asc')->get();

        return response()->json($plans);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:plans,slug',
            'price' => 'required|numeric|min:0',
            'interval' => 'required|string|in:month,year',
            'limits' => 'nullable|array',
            'features' => 'nullable|array',
            'is_active' => 'nullable|boolean',
        ]);

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $plan = Plan::create($validated);

        return response()->json([
            'message' => 'SaaS Plan created successfully.',
            'plan' => $plan,
        ], 201);
    }

    public function show(Plan $plan): JsonResponse
    {
        return response()->json($plan->loadCount('subscriptions'));
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255|unique:plans,slug,' . $plan->id,
            'price' => 'sometimes|required|numeric|min:0',
            'interval' => 'sometimes|required|string|in:month,year',
            'limits' => 'nullable|array',
            'features' => 'nullable|array',
            'is_active' => 'nullable|boolean',
        ]);

        $plan->update($validated);

        return response()->json([
            'message' => 'SaaS Plan updated successfully.',
            'plan' => $plan,
        ]);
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
