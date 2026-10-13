<?php

namespace App\Filament\Widgets;

use App\Models\Tenant;
use App\Models\Subscription;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends BaseWidget
{
    protected function getStats(): array
    {
        // Calculate Active Tenants
        $activeTenants = Tenant::count();

        // Calculate SaaS MRR (Monthly Recurring Revenue)
        $mrr = Subscription::where('status', 'active')
            ->join('plans', 'subscriptions.plan_id', '=', 'plans.id')
            ->sum('plans.price');

        // Calculate GMV across all tenants (Orders grand_total)
        // Since we are using multi-database multi-tenancy (Stancl/Tenancy)
        // We'd have to loop through tenants or get it via an aggregated log/platform_invoice if exists
        // Since looping through all databases is heavy for a dashboard widget, let's see if we have PlatformInvoice

        // Wait, how does this app store global GMV?
        $gmv = 0;
        try {
            $tenants = Tenant::all();
            foreach ($tenants as $tenant) {
                $tenant->run(function () use (&$gmv) {
                    // Check if 'orders' table exists in tenant db
                    if (DB::getSchemaBuilder()->hasTable('orders')) {
                        $gmv += DB::table('orders')->where('status', '!=', 'cancelled')->sum('grand_total');
                    }
                });
            }
        } catch (\Exception $e) {
            $gmv = 0;
        }

        return [
            Stat::make('Gross Merchandise Value (GMV)', number_format($gmv, 2) . ' ₫')
                ->description('Total sales across all tenants')
                ->descriptionIcon('heroicon-m-currency-dollar')
                ->color('success'),

            Stat::make('Active Tenants', $activeTenants)
                ->description('Total active stores')
                ->descriptionIcon('heroicon-m-building-storefront')
                ->color('primary'),

            Stat::make('Monthly Recurring Revenue (MRR)', number_format($mrr, 2) . ' ₫')
                ->description('Revenue from active subscriptions')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
        ];
    }
}