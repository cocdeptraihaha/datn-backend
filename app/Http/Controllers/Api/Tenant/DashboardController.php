<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = tenant('id');

        // ponytail: 1-hour cache. Add per-user/force-refresh parameter when needed.
        $cacheKey = "tenant_{$tenantId}_dashboard_kpis_v2";

        $data = Cache::remember($cacheKey, 3600, function () {
            $now = Carbon::now();
            $thirtyDaysAgo = $now->copy()->subDays(30);
            $sixtyDaysAgo = $now->copy()->subDays(60);

            // Current KPIs
            $currentOrders = Order::where('created_at', '>=', $thirtyDaysAgo)->count();
            $currentRevenue = Order::where('status', '!=', 'cancelled')->where('created_at', '>=', $thirtyDaysAgo)->sum('grand_total');
            $currentCustomers = Customer::where('created_at', '>=', $thirtyDaysAgo)->count();

            // Prev KPIs
            $prevOrders = Order::whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->count();
            $prevRevenue = Order::where('status', '!=', 'cancelled')->whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->sum('grand_total');
            $prevCustomers = Customer::whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->count();

            // Low stock
            $lowStockThreshold = 10;
            $currentLowStock = InventoryLevel::where('available', '<=', $lowStockThreshold)->count();
            // No snapshot history, so report the change as 0 instead of inventing one.
            $prevLowStock = $currentLowStock;

            $calcChange = fn ($current, $prev) => $prev > 0 ? round((($current - $prev) / $prev) * 100, 2) : ($current > 0 ? 100 : 0);

            // Trend
            $trendData = Order::select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('SUM(grand_total) as revenue'),
                DB::raw('COUNT(id) as orders')
            )
                ->where('status', '!=', 'cancelled')
                ->where('created_at', '>=', $thirtyDaysAgo)
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->keyBy('date');

            // Top Products
            // Cache a plain array: config('cache.serializable_classes') is a
            // 3-class allowlist that does not cover Eloquent models/collections,
            // so anything else would come back as __PHP_Incomplete_Class.
            $topProducts = OrderItem::select('product_name', DB::raw('SUM(quantity) as total_sold'), DB::raw('SUM(total) as revenue'))
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.status', '!=', 'cancelled')
                ->where('orders.created_at', '>=', $thirtyDaysAgo)
                ->groupBy('product_name')
                ->orderByDesc('total_sold')
                ->limit(5)
                ->get()
                ->toArray();

            // Fill gaps in the 30-day trend. When the store has no orders at all,
            // return an empty trend so the UI can show "no data" instead of a chart.
            $revenueTrend = [];

            if ($trendData->isNotEmpty()) {
                for ($i = 29; $i >= 0; $i--) {
                    $dateStr = $now->copy()->subDays($i)->format('Y-m-d');
                    $revenueTrend[] = [
                        'date' => $dateStr,
                        'revenue' => $trendData->has($dateStr) ? (float) $trendData[$dateStr]->revenue : 0,
                        'orders' => $trendData->has($dateStr) ? (int) $trendData[$dateStr]->orders : 0,
                    ];
                }
            }

            return [
                'kpis' => [
                    'total_revenue' => [
                        'value' => (float) $currentRevenue,
                        'change' => $calcChange($currentRevenue, $prevRevenue),
                    ],
                    'total_orders' => [
                        'value' => $currentOrders,
                        'change' => $calcChange($currentOrders, $prevOrders),
                    ],
                    'total_customers' => [
                        'value' => $currentCustomers,
                        'change' => $calcChange($currentCustomers, $prevCustomers),
                    ],
                    'low_stock_items' => [
                        'value' => $currentLowStock,
                        'change' => $calcChange($currentLowStock, $prevLowStock),
                    ],
                ],
                'revenue_trend' => $revenueTrend,
                'top_products' => $topProducts,
            ];
        });

        return response()->json(array_merge(['tenant' => $tenantId], $data));
    }
}
