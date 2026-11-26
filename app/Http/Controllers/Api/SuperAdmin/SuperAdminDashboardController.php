<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuperAdminDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $totalTenants = Tenant::count();
        $activeTenants = Tenant::where('status', 'active')->count();
        $suspendedTenants = Tenant::where('status', 'suspended')->count();
        $totalUsers = User::count();
        $totalSuperAdmins = User::where('is_super_admin', true)->count();
        $totalPlans = Plan::count();
        $activeSubscriptions = Subscription::where('status', 'active')->count();

        $recentTenants = Tenant::with(['domains', 'users', 'activeSubscription.plan'])
            ->latest('created_at')
            ->limit(5)
            ->get();

        $planBreakdown = Plan::withCount('subscriptions')->get(['id', 'name', 'slug', 'price', 'subscriptions_count']);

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
        ]);
    }
}
