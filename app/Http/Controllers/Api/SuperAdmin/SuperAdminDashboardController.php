<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\SystemAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\AnalyticsService;
use App\Services\Platform\PlatformStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SuperAdminDashboardController extends Controller
{
    public function __construct(
        private readonly PlatformStatsService $stats,
        private readonly AnalyticsService $analytics,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'extended' => 'nullable|boolean',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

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

        $counts = $this->stats->tenantAndSubscriptionCounts();

        $metrics = [
            'total_tenants' => $totalTenants,
            'active_tenants' => $activeTenants,
            'suspended_tenants' => $suspendedTenants,
            'total_users' => $totalUsers,
            'total_super_admins' => $totalSuperAdmins,
            'total_plans' => $totalPlans,
            'active_subscriptions' => $activeSubscriptions,
            'trialing_tenants' => $counts['trialing_tenants'],
            'expired_tenants' => $counts['expired_tenants'],
            'paid_active_tenants' => $counts['paid_active_tenants'],
        ];

        $payload = [
            'metrics' => $metrics,
            'recent_tenants' => TenantResource::collection($recentTenants)->resolve(),
            'plan_breakdown' => PlanResource::collection($planBreakdown)->resolve(),
            'plan_fees' => ['months' => $this->planFees()],
        ];

        if ($request->boolean('extended') || $request->filled('from') || $request->filled('to')) {
            $extended = $this->extendedPayload($request);
            $periodMetrics = $extended['period_metrics'] ?? [];
            unset($extended['period_metrics']);
            $payload['metrics'] = array_merge($payload['metrics'], $periodMetrics);
            $payload += $extended;
        }

        // Dashboard là payload dựng tay, không phải một entity — dạng C.
        return ApiResponse::item($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function extendedPayload(Request $request): array
    {
        $timezone = 'Asia/Ho_Chi_Minh';
        $to = $request->filled('to') ? Carbon::parse($request->input('to'), $timezone)->endOfDay() : now($timezone)->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->input('from'), $timezone)->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $tenants = Tenant::assigned()->with('domains')->get();
        $growth = [];

        foreach ($tenants as $tenant) {
            $assignedAt = $this->stats->assignedAt($tenant);

            if ($assignedAt->greaterThanOrEqualTo($from) && $assignedAt->lessThanOrEqualTo($to)) {
                $key = $assignedAt->copy()->setTimezone($timezone)->toDateString();
                $growth[$key] = ($growth[$key] ?? 0) + 1;
            }
        }

        ksort($growth);
        $growthSeries = collect($growth)->map(fn ($count, $date) => ['date' => $date, 'new_tenants' => $count])->values()->all();

        $analytics = $this->analytics->report($from->toDateString(), $to->toDateString());

        $openTickets = SupportTicket::query()->whereIn('status', ['open', 'pending'])->count();
        $openSystemAlerts = SystemAlert::query()->where('status', 'open')->count();

        $alerts = array_values(array_filter([
            $this->stats->tenantAndSubscriptionCounts()['expired_tenants'] > 0
                ? ['type' => 'expired_subscriptions', 'count' => $this->stats->tenantAndSubscriptionCounts()['expired_tenants']]
                : null,
            $this->stats->tenantAndSubscriptionCounts()['suspended_tenants'] > 0
                ? ['type' => 'suspended_tenants', 'count' => $this->stats->tenantAndSubscriptionCounts()['suspended_tenants']]
                : null,
            $openTickets > 0 ? ['type' => 'open_support_tickets', 'count' => $openTickets] : null,
            $openSystemAlerts > 0 ? ['type' => 'open_system_alerts', 'count' => $openSystemAlerts] : null,
        ]));

        return [
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'timezone' => $timezone,
            ],
            'period_metrics' => [
                'new_tenants_in_period' => array_sum(array_column($growthSeries, 'new_tenants')),
                'new_users_in_period' => User::query()
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
                    ->count(),
            ],
            'subscription_status' => $analytics['kpis']['subscriptions']['states'],
            'growth' => $growthSeries,
            'alerts' => $alerts,
            'support' => [
                'open_tickets' => $openTickets,
                'list_filter' => ['status' => 'open'],
            ],
            'commerce' => $analytics['kpis']['commerce'],
            'saas_revenue' => $analytics['kpis']['saas_revenue'],
            'data_quality' => [
                'partial_sources' => $analytics['partial_sources'],
                'tenant_status_vs_subscription' => 'Trạng thái shop (active/suspended) tách biệt trạng thái đăng ký (trialing/expired/active).',
            ],
            'links' => [
                'tenants' => '/api/superadmin/tenants',
                'subscriptions_expired' => '/api/superadmin/subscriptions?filter=expired',
                'subscriptions_expiring' => '/api/superadmin/subscriptions?filter=expiring',
                'support_tickets' => '/api/superadmin/support-tickets?status=open',
            ],
        ];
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
