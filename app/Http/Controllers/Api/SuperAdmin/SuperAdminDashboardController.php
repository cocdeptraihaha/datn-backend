<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuperAdminDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $totalTenants = Tenant::assigned()->count();
        $activeTenants = Tenant::where('status', 'active')->count();
        $suspendedTenants = Tenant::where('status', 'suspended')->count();
        $totalUsers = User::count();
        $totalSuperAdmins = User::where('is_super_admin', true)->count();
        $totalPlans = Plan::count();

        $activeSubscriptionCounts = Subscription::query()
            ->fromSub(
                Subscription::query()
                    ->selectRaw('max(id) as id')
                    ->where('status', 'active')
                    ->whereIn('tenant_id', Tenant::assigned()->select('id'))
                    ->groupBy('tenant_id'),
                'latest_active_subscriptions'
            )
            ->join('subscriptions', 'subscriptions.id', '=', 'latest_active_subscriptions.id')
            ->selectRaw('subscriptions.plan_id, count(*) as aggregate')
            ->groupBy('subscriptions.plan_id')
            ->pluck('aggregate', 'plan_id');

        $recentTenants = Tenant::assigned()->with(['domains', 'users', 'activeSubscription.plan'])
            ->orderByRaw('coalesce((select min(domains.created_at) from domains where domains.tenant_id = tenants.id), tenants.created_at) desc')
            ->orderByDesc('tenants.created_at')
            ->orderBy('tenants.id')
            ->limit(5)
            ->get();

        $planBreakdown = Plan::query()->get(['id', 'name', 'slug', 'price']);

        $planBreakdown->each(function (Plan $plan) use ($activeSubscriptionCounts) {
            $plan->subscriptions_count = (int) $activeSubscriptionCounts->get($plan->id, 0);
        });

        $activeSubscriptions = (int) $planBreakdown->sum('subscriptions_count');

        // Dashboard là payload dựng tay, không phải một entity — dạng C.
        return ApiResponse::item([
            'metrics' => [
                'total_tenants' => $totalTenants,
                'active_tenants' => $activeTenants,
                'suspended_tenants' => $suspendedTenants,
                'total_users' => $totalUsers,
                'total_super_admins' => $totalSuperAdmins,
                'total_plans' => $totalPlans,
                'active_subscriptions' => $activeSubscriptions,
            ],
            'recent_tenants' => TenantResource::collection($recentTenants)->resolve(),
            'plan_breakdown' => PlanResource::collection($planBreakdown)->resolve(),
            'plan_fees' => ['months' => $this->planFees()],
        ]);
    }

    private function planFees(): array
    {
        $now = now('Asia/Ho_Chi_Minh')->toImmutable();
        $first = $now->startOfMonth()->subMonths(5);
        $selects = $bindings = $labels = [];

        foreach (range(0, 5) as $index) {
            $month = $first->addMonths($index);
            $labels[$index] = $month->format('Y-m');
            $alias = 'plan_fee_sum_'.$index;
            $selects[] = "SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END) AS {$alias}";
            $bindings[] = $month->utc()->toDateTimeString();
            $bindings[] = $month->addMonth()->utc()->toDateTimeString();
        }

        $row = PlatformInvoice::query()
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', $first->utc()->toDateTimeString())
            ->where('paid_at', '<=', $now->utc()->toDateTimeString())
            ->selectRaw(implode(', ', $selects), $bindings)
            ->toBase()
            ->first();

        $months = [];
        foreach ($labels as $index => $label) {
            $months[] = [
                'month' => $label,
                'amount' => round((float) ($row?->{'plan_fee_sum_'.$index} ?? 0), 2),
            ];
        }

        return $months;
    }
}
