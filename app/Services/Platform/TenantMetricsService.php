<?php

namespace App\Services\Platform;

use App\Models\Tenant;
use App\Models\TenantDailyMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class TenantMetricsService
{
    /**
     * Aggregate one shop per day from its tenant schema and persist centrally.
     * Run by scheduler, never synchronously from dashboard/analytics requests.
     *
     * @return array{date: string, tenants_total: int, tenants_ok: int, tenants_failed: int, partial: bool}
     */
    public function aggregateDay(string $date): array
    {
        $day = Carbon::parse($date)->toDateString();
        $tenants = Tenant::query()->assigned()->orderBy('id')->get();
        $ok = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $metrics = $tenant->run(function () use ($day) {
                    if (! Schema::hasTable('orders')) {
                        throw new RuntimeException('orders table is not available');
                    }

                    $start = Carbon::parse($day)->startOfDay();
                    $end = Carbon::parse($day)->endOfDay();

                    $orders = DB::table('orders')
                        ->whereIn('status', ['confirmed', 'completed'])
                        ->whereBetween('created_at', [$start, $end])
                        ->get(['id', 'grand_total']);

                    $orderIds = [];
                    $gmvCents = 0;

                    foreach ($orders as $order) {
                        $orderIds[] = (int) $order->id;
                        $gmvCents += (int) round(((float) $order->grand_total) * 100);
                    }

                    $sandboxOrderIds = [];

                    if ($orderIds !== []
                        && Schema::hasTable('payment_events')
                        && Schema::hasColumn('payment_events', 'is_sandbox')) {
                        $sandboxOrderIds = DB::table('payment_events')
                            ->whereIn('order_id', $orderIds)
                            ->where('event_type', 'bank_ipn_matched')
                            ->where('is_sandbox', true)
                            ->pluck('order_id')
                            ->map(fn ($id) => (int) $id)
                            ->unique()
                            ->all();
                    }

                    $sandboxSet = array_flip($sandboxOrderIds);
                    $sandboxOrders = 0;
                    $sandboxPaidCents = 0;

                    foreach ($orders as $order) {
                        if (isset($sandboxSet[(int) $order->id])) {
                            $sandboxOrders++;
                            $sandboxPaidCents += (int) round(((float) $order->grand_total) * 100);
                        }
                    }

                    return [
                        'orders_count' => count($orders),
                        'gmv' => number_format($gmvCents / 100, 2, '.', ''),
                        'sandbox_paid_orders' => $sandboxOrders,
                        'sandbox_paid_amount' => number_format($sandboxPaidCents / 100, 2, '.', ''),
                    ];
                });

                $this->storeMetric($tenant->id, $day, $metrics + [
                    'source_status' => 'ok',
                    'error' => null,
                    'aggregated_at' => now(),
                ]);
                $ok++;
            } catch (Throwable $exception) {
                $this->storeMetric($tenant->id, $day, [
                    'orders_count' => 0,
                    'gmv' => 0,
                    'sandbox_paid_orders' => 0,
                    'sandbox_paid_amount' => 0,
                    'source_status' => 'error',
                    'error' => mb_substr($exception->getMessage(), 0, 500),
                    'aggregated_at' => now(),
                ]);
                $failed++;
            }
        }

        return [
            'date' => $day,
            'tenants_total' => $tenants->count(),
            'tenants_ok' => $ok,
            'tenants_failed' => $failed,
            'partial' => $failed > 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function storeMetric(string $tenantId, string $day, array $attributes): void
    {
        $metric = TenantDailyMetric::query()
            ->where('tenant_id', $tenantId)
            ->whereDate('metric_date', $day)
            ->first() ?? new TenantDailyMetric(['tenant_id' => $tenantId]);

        $metric->forceFill($attributes + ['metric_date' => $day])->save();
    }
}
