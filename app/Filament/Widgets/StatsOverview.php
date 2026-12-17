<?php

namespace App\Filament\Widgets;

use App\Models\TenantDailyMetric;
use App\Services\Platform\PlatformStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends BaseWidget
{
    protected function getStats(): array
    {
        $stats = app(PlatformStatsService::class);

        // Active Tenants = assigned shops whose status is active (not pool/provisioning).
        $activeTenants = $stats->activeTenantsCount();

        // SaaS MRR normalized monthly for effective paid subscriptions.
        $mrr = $stats->mrr();

        // GMV đọc từ bảng tổng hợp ngày (scheduled), không fanout schema đồng bộ.
        $gmv = (float) TenantDailyMetric::query()
            ->where('source_status', 'ok')
            ->where('metric_date', '>=', now()->subDays(29)->toDateString())
            ->sum('gmv');

        return [
            Stat::make('Gross Merchandise Value (GMV)', number_format($gmv, 2).' ₫')
                ->description('Scheduled daily shop metrics, last 30 days (not revenue)')
                ->descriptionIcon('heroicon-m-currency-dollar')
                ->color('success'),

            Stat::make('Active Tenants', $activeTenants)
                ->description('Assigned stores with active status')
                ->descriptionIcon('heroicon-m-building-storefront')
                ->color('primary'),

            Stat::make('Monthly Recurring Revenue (MRR)', number_format($mrr, 2).' ₫')
                ->description('Effective paid subscriptions, normalized monthly')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
        ];
    }
}
