<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SuperAdminTenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Tenant::with(['domains', 'users', 'activeSubscription.plan']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('id', 'ilike', "%{$search}%")
                  ->orWhereHas('domains', fn ($dq) => $dq->where('domain', 'ilike', "%{$search}%"))
                  ->orWhereHas('users', fn ($uq) => $uq->where('email', 'ilike', "%{$search}%")->orWhere('name', 'ilike', "%{$search}%"));
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $tenants = $query->latest('created_at')->paginate($request->input('per_page', 15));

        return response()->json($tenants);
    }

    public function show(string $id): JsonResponse
    {
        $tenant = Tenant::with(['domains', 'users', 'subscriptions.plan'])
            ->findOrFail($id);

        $productCount = 0;
        $orderCount = 0;

        try {
            $tenant->run(function () use (&$productCount, &$orderCount) {
                if (\Illuminate\Support\Facades\Schema::hasTable('products')) {
                    $productCount = \App\Models\Product::count();
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('orders')) {
                    $orderCount = \App\Models\Order::count();
                }
            });
        } catch (\Throwable $e) {
            // Schema might not be initialized yet
        }

        return response()->json([
            'tenant' => $tenant,
            'stats' => [
                'products_count' => $productCount,
                'orders_count' => $orderCount,
            ],
        ]);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:active,suspended',
        ]);

        $tenant = Tenant::findOrFail($id);
        $tenant->status = $validated['status'];
        $tenant->save();

        return response()->json([
            'message' => "Tenant status updated to {$tenant->status}.",
            'tenant' => $tenant->load(['domains', 'activeSubscription.plan']),
        ]);
    }

    public function updateSubscription(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => 'required|exists:plans,id',
            'status' => 'nullable|string|in:active,trialing,past_due,cancelled,suspended',
            'ends_at' => 'nullable|date',
        ]);

        $tenant = Tenant::findOrFail($id);
        $plan = Plan::findOrFail($validated['plan_id']);

        // Mark current active subscriptions as superseded
        Subscription::where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->update(['status' => 'cancelled']);

        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => $validated['status'] ?? 'active',
            'starts_at' => Carbon::now(),
            'ends_at' => $validated['ends_at'] ?? Carbon::now()->addMonth(),
        ]);

        return response()->json([
            'message' => 'Tenant subscription updated successfully.',
            'subscription' => $subscription->load('plan'),
            'tenant' => $tenant->fresh(['domains', 'activeSubscription.plan']),
        ]);
    }
}
