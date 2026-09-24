<?php

namespace App\Filament\Widgets;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends BaseWidget
{
    protected function getStats(): array
    {
        $totalTenants = Tenant::count();
        $activeTenants = Tenant::where('status', 'active')->count();
        $totalUsers = User::count();
        $activePlans = Plan::where('is_active', true)->count();
        $activeSubscriptions = Subscription::where('status', 'active')->count();

        return [
            Stat::make('Total Tenants', $totalTenants)
                ->description("{$activeTenants} active stores")
                ->descriptionIcon('heroicon-m-building-storefront')
                ->color('success'),

            Stat::make('Registered Users', $totalUsers)
                ->description('Store owners & staff')
                ->descriptionIcon('heroicon-m-users')
                ->color('primary'),

            Stat::make('Active Subscriptions', $activeSubscriptions)
                ->description("Across {$activePlans} available plans")
                ->descriptionIcon('heroicon-m-credit-card')
                ->color('warning'),
        ];
    }
}
