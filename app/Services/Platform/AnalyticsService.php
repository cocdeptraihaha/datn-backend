<?php

namespace App\Services\Platform;

use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use App\Models\User;
use Illuminate\Support\Carbon;

class AnalyticsService
{
    /**
     * @return array<string, mixed>
     */
    public function report(?string $from, ?string $to): array
    {
        $timezone = 'Asia/Ho_Chi_Minh';
        $toDate = $to ? Carbon::parse($to, $timezone)->endOfDay() : now($timezone)->endOfDay();
        $fromDate = $from ? Carbon::parse($from, $timezone)->startOfDay() : $toDate->copy()->subDays(29)->startOfDay();

        if ($fromDate->greaterThan($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $tenants = Tenant::query()->assigned()->with(['domains', 'subscriptions.plan'])->get();

        $stats = app(PlatformStatsService::class);
        $tenantRows = [];
        $newTenants = 0;

        foreach ($tenants as $tenant) {
            $assignedAt = $stats->assignedAt($tenant);
            $tenantRows[] = [
                'id' => $tenant->id,
                'status' => $tenant->status,
                'assigned_at' => $assignedAt,
            ];

            if ($assignedAt->betweenIncluded($fromDate->copy()->setTimezone($assignedAt->timezone), $toDate->copy()->setTimezone($assignedAt->timezone))) {
                $newTenants++;
            }
        }

        $tenantStatus = [
            'active' => $tenants->where('status', 'active')->count(),
            'suspended' => $tenants->where('status', 'suspended')->count(),
        ];

        $subscriptionStates = ['active_paid' => 0, 'active_free' => 0, 'trialing' => 0, 'expired' => 0, 'cancelled' => 0, 'none' => 0];
        $planDistribution = [];

        foreach ($tenants as $tenant) {
            $state = $stats->subscriptionState($tenant);
            $subscriptionStates[$state] = ($subscriptionStates[$state] ?? 0) + 1;

            $effective = $stats->effectiveSubscription($tenant);

            if ($effective?->plan !== null) {
                $planName = $effective->plan->name;
                $planDistribution[$planName] = ($planDistribution[$planName] ?? 0) + 1;
            }
        }

        $mrr = $stats->mrr();
        $paidShops = $subscriptionStates['active_paid'];
        $arr = round($mrr * 12, 2);
        $arpu = $paidShops > 0 ? round($mrr / $paidShops, 2) : null;

        $retention = $this->retentionMetrics($tenants, $fromDate, $toDate);
        $trialToPaid = $this->trialToPaidMetrics($fromDate, $toDate);

        $invoices = PlatformInvoice::query()
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$fromDate->copy()->utc(), $toDate->copy()->utc()])
            ->get(['amount', 'refunded_amount', 'environment']);

        $saasCollected = round((float) $invoices->sum(fn (PlatformInvoice $invoice) => (float) $invoice->amount - (float) $invoice->refunded_amount), 2);

        $openTickets = SupportTicket::query()->whereIn('status', ['open', 'pending'])->count();
        $resolvedTickets = SupportTicket::query()
            ->whereNotNull('resolved_at')
            ->whereBetween('resolved_at', [$fromDate->copy()->utc(), $toDate->copy()->utc()])
            ->get(['created_at', 'resolved_at']);

        $avgResolutionHours = null;
        if ($resolvedTickets->isNotEmpty()) {
            $avgResolutionHours = round(
                $resolvedTickets->avg(fn (SupportTicket $ticket) => $ticket->created_at && $ticket->resolved_at
                    ? $ticket->created_at->diffInMinutes($ticket->resolved_at) / 60
                    : 0),
                2,
            );
        }

        $commerce = $this->commerceMetrics($tenants, $fromDate, $toDate);

        $partialSources = [];
        if ($commerce['partial']) {
            $partialSources[] = 'commerce (scheduled tenant daily metrics)';
        }
        if ($retention['churn_rate'] === null) {
            $partialSources[] = 'churn_retention (insufficient cohort)';
        }
        if ($trialToPaid['rate'] === null) {
            $partialSources[] = 'trial_to_paid (insufficient cohort)';
        }

        $centralUsers = User::query()->count();
        $newUsers = User::query()
            ->whereBetween('created_at', [$fromDate->copy()->utc(), $toDate->copy()->utc()])
            ->count();

        return [
            'period' => [
                'from' => $fromDate->toDateString(),
                'to' => $toDate->toDateString(),
                'timezone' => $timezone,
                'currency' => (string) config('subscription.currency', 'VND'),
                'generated_at' => now()->toIso8601String(),
            ],
            'kpis' => [
                'tenants' => [
                    'total' => $tenants->count(),
                    'new_in_period' => $newTenants,
                    'active' => $tenantStatus['active'],
                    'suspended' => $tenantStatus['suspended'],
                    'status_breakdown' => $tenantStatus,
                ],
                'users' => [
                    'total_central_accounts' => $centralUsers,
                    'new_in_period' => $newUsers,
                ],
                'subscriptions' => [
                    'states' => $subscriptionStates,
                    'plan_distribution' => $planDistribution,
                    'mrr' => $mrr,
                    'arr' => $arr,
                    'arpu_per_paid_shop' => $arpu,
                    'paid_shops' => $paidShops,
                    'note' => 'MRR chuẩn hóa theo tháng từ gói trả phí đang hiệu lực; ARR = 12 × MRR; ARPU = MRR / shop trả phí.',
                ],
                'retention' => $retention,
                'trial_to_paid' => $trialToPaid,
                'saas_revenue' => [
                    'collected_net_in_period' => $saasCollected,
                    'paid_invoices' => $invoices->count(),
                    'environment' => 'sandbox',
                    'note' => 'Hoàn phí đã trừ; là số mô phỏng sandbox, không phải tiền thật.',
                ],
                'support' => [
                    'open_tickets' => $openTickets,
                    'resolved_in_period' => $resolvedTickets->count(),
                    'avg_resolution_hours' => $avgResolutionHours,
                ],
                'commerce' => $commerce,
            ],
            'partial_sources' => $partialSources,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function retentionMetrics($tenants, Carbon $fromDate, Carbon $toDate): array
    {
        $fromUtc = $fromDate->copy()->utc();
        $toUtc = $toDate->copy()->utc();

        $subscriptions = Subscription::query()->with('plan')->get();
        $paidSubs = $subscriptions->filter(fn (Subscription $subscription) => (float) ($subscription->plan?->price ?? 0) > 0);

        $startTenantIds = $paidSubs
            ->filter(function (Subscription $subscription) use ($fromUtc) {
                $startedBefore = $subscription->starts_at === null || $subscription->starts_at->lte($fromUtc);
                $activeAtStart = $subscription->ends_at === null
                    ? $subscription->status !== 'cancelled'
                    : $subscription->ends_at->gt($fromUtc);

                return $startedBefore && $activeAtStart && $subscription->tenant_id !== null;
            })
            ->pluck('tenant_id')
            ->unique();

        $endTenantIds = $paidSubs
            ->filter(function (Subscription $subscription) use ($toUtc) {
                if (! in_array($subscription->status, ['active', 'trialing'], true)) {
                    return false;
                }

                return $subscription->ends_at === null || $subscription->ends_at->gt($toUtc);
            })
            ->pluck('tenant_id')
            ->unique();

        $cohort = $startTenantIds->count();

        if ($cohort === 0) {
            return [
                'paid_shops_at_period_start' => 0,
                'retained_shops' => 0,
                'churn_rate' => null,
                'retention_rate' => null,
                'note' => 'Chưa xác định do mẫu số bằng 0.',
            ];
        }

        $retained = $startTenantIds->intersect($endTenantIds)->count();

        return [
            'paid_shops_at_period_start' => $cohort,
            'retained_shops' => $retained,
            'churn_rate' => round(($cohort - $retained) / $cohort, 4),
            'retention_rate' => round($retained / $cohort, 4),
            'note' => 'Cùng nhóm shop trả phí đầu kỳ; theo dõi số rời và còn lại.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function trialToPaidMetrics(Carbon $fromDate, Carbon $toDate): array
    {
        $cohort = Subscription::query()
            ->with('plan')
            ->whereNotNull('trial_ends_at')
            ->whereBetween('starts_at', [$fromDate->copy()->utc(), $toDate->copy()->utc()])
            ->where('trial_ends_at', '<=', $toDate->copy()->utc())
            ->get();

        if ($cohort->isEmpty()) {
            return [
                'cohort' => 0,
                'converted' => 0,
                'rate' => null,
                'note' => 'Chưa xác định do chưa có nhóm trial đủ thời gian quan sát.',
            ];
        }

        $converted = $cohort->filter(fn (Subscription $subscription) => $subscription->status === 'active'
            && ((float) ($subscription->plan?->price ?? 0)) > 0)->count();

        return [
            'cohort' => $cohort->count(),
            'converted' => $converted,
            'rate' => round($converted / $cohort->count(), 4),
            'note' => 'Nhóm bắt đầu trial trong kỳ và đã hết thời gian quan sát tại cuối kỳ.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function commerceMetrics($tenants, Carbon $fromDate, Carbon $toDate): array
    {
        $tenantIds = $tenants->pluck('id')->map(fn ($id) => (string) $id)->values();
        $days = (int) max(1, $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay()) + 1);
        $expectedTenantDays = $tenantIds->count() * $days;

        $rows = TenantDailyMetric::query()
            ->whereIn('tenant_id', $tenantIds)
            ->whereDate('metric_date', '>=', $fromDate->toDateString())
            ->whereDate('metric_date', '<=', $toDate->toDateString())
            ->get();

        $okRows = $rows->where('source_status', 'ok');
        $errorRows = $rows->where('source_status', '!=', 'ok')->count();
        $recorded = $rows->count();
        $missing = max(0, $expectedTenantDays - $recorded) + $errorRows;
        $partial = $expectedTenantDays > 0 && ($missing > 0 || $recorded < $expectedTenantDays);
        $available = $okRows->isNotEmpty();

        $orders = (int) $okRows->sum('orders_count');
        $gmv = round((float) $okRows->sum('gmv'), 2);
        $sandboxPaidOrders = (int) $okRows->sum('sandbox_paid_orders');
        $sandboxPaidAmount = round((float) $okRows->sum('sandbox_paid_amount'), 2);
        $nonSandboxGmv = round($gmv - $sandboxPaidAmount, 2);

        return [
            'available' => $available,
            'partial' => $partial,
            'source' => 'tenant_daily_metrics',
            'tenants_measured' => $okRows->pluck('tenant_id')->unique()->count(),
            'tenants_unavailable' => $tenantIds->count() - $okRows->pluck('tenant_id')->unique()->count(),
            'tenants_total' => $tenantIds->count(),
            'expected_tenant_days' => $expectedTenantDays,
            'recorded_tenant_days' => $recorded,
            'missing_tenant_days' => $missing,
            'orders' => $available ? $orders : null,
            'gmv' => $available ? $gmv : null,
            'aov' => $available && $orders > 0 ? round($gmv / $orders, 2) : null,
            'sandbox_paid_orders' => $available ? $sandboxPaidOrders : null,
            'sandbox_paid_amount' => $available ? $sandboxPaidAmount : null,
            'non_sandbox_gmv' => $available ? $nonSandboxGmv : null,
            'reconciliation' => [
                'gmv' => $available ? $gmv : null,
                'sandbox_paid_amount' => $available ? $sandboxPaidAmount : null,
                'non_sandbox_gmv' => $available ? $nonSandboxGmv : null,
                'note' => 'GMV gồm đơn đã chốt (confirmed/completed). sandbox_paid_amount là phần đi qua Bank Hub/SePay sandbox (mô phỏng), không phải doanh thu thật và không phải doanh thu Tenantify.',
            ],
            'note' => $available
                ? 'Tổng hợp từ tenant_daily_metrics theo lịch (không fanout schema đồng bộ); thiếu ngày/shop hoặc lỗi nguồn được báo partial.'
                : 'Chưa có dữ liệu tenant_daily_metrics cho khoảng này; chạy metrics:aggregate-daily theo lịch.',
        ];
    }
}
