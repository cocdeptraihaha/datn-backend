<?php

namespace App\Filament\Widgets;

use App\Models\Tenant;
use Filament\Widgets\ChartWidget;
use Carbon\Carbon;

class NewTenantsChart extends ChartWidget
{
    protected static ?string $heading = 'New Tenants (Last 30 Days)';
    
    protected static ?int $sort = 2;

    protected function getData(): array
    {
        $data = Tenant::where('created_at', '>=', Carbon::now()->subDays(30))
            ->groupBy('date')
            ->orderBy('date')
            ->get([
                \DB::raw('DATE(created_at) as date'),
                \DB::raw('count(*) as count')
            ])
            ->pluck('count', 'date');

        // Fill in missing dates with 0
        $dates = collect();
        for ($i = 29; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $dates->put($date, $data->get($date, 0));
        }

        return [
            'datasets' => [
                [
                    'label' => 'New Tenants',
                    'data' => $dates->values()->toArray(),
                    'fill' => 'start',
                ],
            ],
            'labels' => $dates->keys()->toArray(),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
