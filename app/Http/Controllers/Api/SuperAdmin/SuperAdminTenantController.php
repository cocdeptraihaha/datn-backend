<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\UpdateTenantStatusRequest;
use App\Http\Requests\SuperAdmin\UpdateTenantSubscriptionRequest;
use App\Http\Resources\SubscriptionResource;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class SuperAdminTenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Tenant::assigned()->with(['domains', 'users', 'activeSubscription.plan']);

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

        return ApiResponse::paginated(
            $query->latest('created_at')->paginate($request->input('per_page', 15))
                ->through(fn (Tenant $tenant) => TenantResource::make($tenant)->resolve()),
        );
    }

    public function show(string $id): JsonResponse
    {
        $tenant = Tenant::with(['domains', 'users', 'subscriptions.plan'])->findOrFail($id);

        $productCount = 0;
        $orderCount = 0;

        try {
            $tenant->run(function () use (&$productCount, &$orderCount) {
                if (Schema::hasTable('products')) {
                    $productCount = Product::count();
                }
                if (Schema::hasTable('orders')) {
                    $orderCount = Order::count();
                }
            });
        } catch (\Throwable $e) {
            // Schema might not be initialized yet
        }

        return ApiResponse::entity(TenantResource::make($tenant), null, [
            'stats' => [
                'products_count' => $productCount,
                'orders_count' => $orderCount,
            ],
        ]);
    }

    public function updateStatus(UpdateTenantStatusRequest $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $tenant->status = $request->validated('status');
        $tenant->save();

        return ApiResponse::entity(
            TenantResource::make($tenant->load(['domains', 'activeSubscription.plan'])),
            "Tenant status updated to {$tenant->status}.",
        );
    }

    public function updateSubscription(UpdateTenantSubscriptionRequest $request, string $id): JsonResponse
    {
        $validated = $request->validated();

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

        return ApiResponse::entity(
            SubscriptionResource::make($subscription->load('plan')),
            'Tenant subscription updated successfully.',
            ['tenant' => TenantResource::make($tenant->fresh(['domains', 'activeSubscription.plan']))],
        );
    }
}
