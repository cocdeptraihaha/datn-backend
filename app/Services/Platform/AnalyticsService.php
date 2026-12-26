<?php

namespace App\Services\Platform;

use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use App\Models\User;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Models\Domain;

class AnalyticsService
{
    /**
     * @return array<string, mixed>
     */
    public function report(?string $from, ?string $to, bool $allTime = false): array
    {
        $timezone = 'Asia/Ho_Chi_Minh';
        $toDate = ! $allTime && $to ? Carbon::parse($to, $timezone)->endOfDay() : now($timezone)->endOfDay();
        $fromDate = $allTime
            ? $this->earliestReportDate($toDate)
            : ($from ? Carbon::parse($from, $timezone)->startOfDay() : $toDate->copy()->subDays(29)->startOfDay());

        if ($fromDate->greaterThan($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $tenants = Tenant::query()->assigned()->with(['domains', 'subscriptions.plan'])->get();

        $stats = app(PlatformStatsService::class);
        // Use the same assigned-at definition for both the KPI and growth buckets.
        // Long reports use progressively coarser buckets instead of materializing every day.
        $days = (int) $fromDate->diffInDays($toDate);
        $granularity = $days <= 90 ? 'day' : ($days <= 365 * 5 ? 'month' : ($days <= 365 * 60 ? 'year' : 'decade'));
        $growth = [];

        foreach ($tenants as $tenant) {
            $assignedAt = $stats->assignedAt($tenant)->copy()->setTimezone($timezone);

            if ($assignedAt->betweenIncluded($fromDate, $toDate)) {
                $key = match ($granularity) {
                    'day' => $assignedAt->toDateString(),
                    'month' => $assignedAt->format('Y-m'),
                    'year' => $assignedAt->format('Y'),
                    default => (string) ((int) floor($assignedAt->year / 10) * 10),
                };
                $growth[$key] = ($growth[$key] ?? 0) + 1;
            }
        }

        ksort($growth);
        $growthSeries = collect($growth)->map(fn (int $count, $bucket) => [
            'date' => $granularity === 'day' ? (string) $bucket : null,
            'label' => match ($granularity) {
                'month' => Carbon::createFromFormat('!Y-m', (string) $bucket, $timezone)->format('m/Y'),
                'year' => (string) $bucket,
                'decade' => $bucket.'–'.((int) $bucket + 9),
                default => null,
            },
            'new_tenants' => $count,
        ])->values()->all();
        $newTenants = array_sum($growth);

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

        // Platform billing is currently sandbox-only. Do not mix any differently
        // labelled invoice with the synthetic receipt KPI.
        $sandboxInvoices = PlatformInvoice::query()
            ->where('environment', 'sandbox')
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$fromDate->copy()->utc(), $toDate->copy()->utc()])
            ->selectRaw('count(*) as invoice_count, coalesce(sum(amount - coalesce(refunded_amount, 0)), 0) as net_collected')
            ->toBase()->first();
        $saasCollected = round((float) ($sandboxInvoices?->net_collected ?? 0), 2);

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

        $commerce = $this->commerceMetrics($tenants, $fromDate, $toDate, $allTime);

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
                'all_time' => $allTime,
                'currency' => (string) config('subscription.currency', 'VND'),
                'generated_at' => now()->toIso8601String(),
            ],
            'growth' => $growthSeries,
            'growth_granularity' => $granularity,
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
                    'paid_invoices' => (int) ($sandboxInvoices?->invoice_count ?? 0),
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

    /** Start at the earliest actual record among the report's sources (including
     * the oldest domain of assigned tenants). Empty reports use today, not a
     * fabricated historical date. All-time reports end today in Vietnam time.
     */
    private function earliestReportDate(Carbon $toDate): Carbon
    {
        $assignedIds = Tenant::query()->assigned()->select('id');
        $earliest = [
            Tenant::query()->assigned()->min('created_at'),
            Domain::query()->whereIn('tenant_id', clone $assignedIds)->min('created_at'),
            User::query()->min('created_at'),
            Subscription::query()->min('starts_at'),
            PlatformInvoice::query()->where('status', 'paid')->min('paid_at'),
            SupportTicket::query()->min('resolved_at'),
        ];
        $timezone = $toDate->timezone;
        $dates = collect($earliest)->filter()->map(fn ($value) => Carbon::parse($value, 'UTC')->setTimezone($timezone)->startOfDay());
        // metric_date is already a local calendar day, not a UTC timestamp.
        $metricDate = TenantDailyMetric::query()->whereIn('tenant_id', $assignedIds)->min('metric_date');
        if ($metricDate !== null) {
            $dates->push(Carbon::parse($metricDate, $timezone)->startOfDay());
        }
        $dates->push($toDate->copy()->startOfDay());

        return $dates->sort()->first();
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
    private function commerceMetrics($tenants, Carbon $fromDate, Carbon $toDate, bool $allTime): array
    {
        $tenantIds = $tenants->pluck('id')->map(fn ($id) => (string) $id)->values();
        $days = (int) max(1, $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay()) + 1);
        $expectedTenantDays = $tenantIds->count() * $days;

        if ($allTime) {
            // A shop is not expected to have daily metrics from before it was assigned.
            $stats = app(PlatformStatsService::class);
            $expectedTenantDays = $tenants->sum(function (Tenant $tenant) use ($stats, $fromDate, $toDate) {
                $start = $stats->assignedAt($tenant)->copy()->setTimezone($fromDate->timezone)->startOfDay()->max($fromDate);

                return $start->gt($toDate) ? 0 : (int) ($start->diffInDays($toDate->copy()->startOfDay()) + 1);
            });
        }

        // Aggregate in SQL; an all-time report must not keep every daily metric in PHP memory.
        $row = TenantDailyMetric::query()
            ->whereIn('tenant_id', $tenantIds)
            ->whereDate('metric_date', '>=', $fromDate->toDateString())
            ->whereDate('metric_date', '<=', $toDate->toDateString())
            ->selectRaw("count(*) as recorded, sum(case when source_status = 'ok' then 1 else 0 end) as ok_count,
                count(distinct case when source_status = 'ok' then tenant_id end) as tenants_measured,
                sum(case when source_status = 'ok' then orders_count else 0 end) as orders_total,
                sum(case when source_status = 'ok' then gmv else 0 end) as gmv_total,
                sum(case when source_status = 'ok' then sandbox_paid_orders else 0 end) as sandbox_orders,
                sum(case when source_status = 'ok' then sandbox_paid_amount else 0 end) as sandbox_amount")
            ->toBase()->first();

        $recorded = (int) ($row?->recorded ?? 0);
        $okCount = (int) ($row?->ok_count ?? 0);
        $missing = max(0, $expectedTenantDays - $recorded) + ($recorded - $okCount);
        $partial = $expectedTenantDays > 0 && $missing > 0;
        $available = $okCount > 0;
        $tenantsMeasured = (int) ($row?->tenants_measured ?? 0);

        $orders = (int) ($row?->orders_total ?? 0);
        $gmv = round((float) ($row?->gmv_total ?? 0), 2);
        $sandboxPaidOrders = (int) ($row?->sandbox_orders ?? 0);
        $sandboxPaidAmount = round((float) ($row?->sandbox_amount ?? 0), 2);
        $nonSandboxGmv = round($gmv - $sandboxPaidAmount, 2);

        return [
            'available' => $available,
            'partial' => $partial,
            'source' => 'tenant_daily_metrics',
            'tenants_measured' => $tenantsMeasured,
            'tenants_unavailable' => $tenantIds->count() - $tenantsMeasured,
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
