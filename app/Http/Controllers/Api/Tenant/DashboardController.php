<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Support\Money;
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
        // v3: thêm customer_trend/status_counts/recent_orders — bump để không
        // trả payload cache cũ thiếu field.
        // v4: thêm `measures` (đơn đã chốt, doanh thu bàn giao, tiền thực thu,
        // COD chờ remittance, sandbox) — bump để không trả payload cache cũ.
        $cacheKey = "tenant_{$tenantId}_dashboard_kpis_v4";

        $data = Cache::remember($cacheKey, 3600, function () {
            $now = Carbon::now();
            $thirtyDaysAgo = $now->copy()->subDays(30);
            $sixtyDaysAgo = $now->copy()->subDays(60);

            // Authoritative, reproducible measures from order lifecycle events.
            // "Booked" = confirmed in the window and not cancelled now.
            $bookedOrders = Order::whereNotNull('confirmed_at')
                ->where('confirmed_at', '>=', $thirtyDaysAgo)
                ->where('status', '!=', 'cancelled')
                ->count();

            // "Goods revenue" follows the documented hand-over rule: an order
            // counts once the goods were handed over, valued at goods value
            // (subtotal minus discounts), excluding shipping. `delivered_at` is
            // stamped once at hand-over, so a later COD remittance cannot move
            // revenue to another period.
            $handedOver = fn () => Order::query()
                ->where('status', '!=', 'cancelled')
                ->whereNotNull('delivered_at')
                ->where('delivered_at', '>=', $thirtyDaysAgo);

            $goodsRevenueDong = (int) $handedOver()
                ->get(['subtotal', 'discount_total'])
                ->sum(function (Order $order): int {
                    $goods = Money::toCents((string) $order->subtotal) - Money::toCents((string) $order->discount_total);

                    return Money::centsToDong(max(0, $goods));
                });

            // Orders handed over but without a hand-over timestamp are measured
            // incompletely; they are reported separately, never invented.
            $undatedDeliveredOrders = Order::query()
                ->where('status', '!=', 'cancelled')
                ->whereNull('delivered_at')
                ->where('fulfillment_status', 'delivered')
                ->count();

            // "Real receipt" is money actually received, never the order total,
            // and never sandbox. COD remittance comes from the order evidence;
            // bank receipt comes from matched IPN events.
            $codRemittedDong = (int) Order::query()
                ->whereNotNull('cod_remitted_at')
                ->where('cod_remitted_at', '>=', $thirtyDaysAgo)
                ->get(['cod_remitted_dong'])
                ->sum(fn (Order $order): int => (int) $order->cod_remitted_dong);

            $bankReceivedDong = (int) PaymentEvent::query()
                ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
                ->where('occurred_at', '>=', $thirtyDaysAgo)
                ->where('is_sandbox', false)
                ->get(['amount_dong'])
                ->sum(fn (PaymentEvent $event): int => (int) $event->amount_dong);

            // Simulated Bank Hub sandbox receipts are shown separately, never
            // counted as real money.
            $sandboxReceivedDong = (int) PaymentEvent::query()
                ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
                ->where('occurred_at', '>=', $thirtyDaysAgo)
                ->where('is_sandbox', true)
                ->get(['amount_dong'])
                ->sum(fn (PaymentEvent $event): int => (int) $event->amount_dong);

            // COD collected from the customer but not yet remitted to the shop.
            $codPendingRemittanceDong = (int) Order::query()
                ->where('payment_method', 'cod')
                ->whereNotNull('cod_collected_at')
                ->whereNull('cod_remitted_at')
                ->get(['cod_collected_dong'])
                ->sum(fn (Order $order): int => (int) $order->cod_collected_dong);

            // Orders from before lifecycle timestamps existed cannot be measured
            // by the rules above; count them so the UI can label history honestly.
            $legacyUnmeasuredOrders = Order::query()
                ->whereNull('confirmed_at')
                ->where('created_at', '<', $thirtyDaysAgo->copy()->subMonths(6))
                ->count();

            $sandboxOrders = Order::query()
                ->where('payment_method', 'banking')
                ->whereHas('bankHubPayment')
                ->where('created_at', '>=', $thirtyDaysAgo)
                ->count();

            $openReconciliations = PaymentReconciliation::query()
                ->where('status', PaymentReconciliation::OPEN)
                ->count();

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

            // Khách hàng mới theo ngày, cùng cửa sổ 30 ngày như doanh thu.
            $customerTrendData = Customer::select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(id) as total')
            )
                ->where('created_at', '>=', $thirtyDaysAgo)
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->keyBy('date');

            $customerTrend = [];

            if ($customerTrendData->isNotEmpty()) {
                for ($i = 29; $i >= 0; $i--) {
                    $dateStr = $now->copy()->subDays($i)->format('Y-m-d');
                    $customerTrend[] = [
                        'date' => $dateStr,
                        'total' => $customerTrendData->has($dateStr) ? (int) $customerTrendData[$dateStr]->total : 0,
                    ];
                }
            }

            // Store-wide order counts, not filtered by the trend window.
            $statusCounts = [
                'open' => Order::where('status', 'open')->count(),
                'confirmed' => Order::where('status', 'confirmed')->count(),
                'completed' => Order::where('status', 'completed')->count(),
                'cancelled' => Order::where('status', 'cancelled')->count(),
            ];

            // Cache plain arrays: the cache store only accepts allowlisted classes.
            $recentOrders = Order::query()
                ->latest('created_at')
                ->limit(5)
                ->get()
                ->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer_name,
                    'payment_method' => $order->payment_method,
                    'grand_total' => $order->grand_total,
                    'status' => $order->status,
                    'created_at' => $order->created_at?->toIso8601String(),
                ])
                ->all();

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
                'customer_trend' => $customerTrend,
                'status_counts' => $statusCounts,
                'recent_orders' => $recentOrders,
                'top_products' => $topProducts,
                // Authoritative measures (whole đồng) that the UI must label
                // exactly: booked != goods handed over != money received.
                'measures' => [
                    'window_days' => 30,
                    'booked_orders' => $bookedOrders,
                    'goods_revenue_dong' => $goodsRevenueDong,
                    'handover_rule' => 'goods value (subtotal minus discounts, excluding shipping) counted when delivered_at is stamped; cancelled excluded',
                    'real_receipt_dong' => $codRemittedDong + $bankReceivedDong,
                    'cod_remitted_dong' => $codRemittedDong,
                    'bank_received_dong' => $bankReceivedDong,
                    'sandbox_received_dong' => $sandboxReceivedDong,
                    'sandbox_excluded_from_real' => true,
                    'cod_pending_remittance_dong' => $codPendingRemittanceDong,
                    'sandbox_orders' => $sandboxOrders,
                    'open_reconciliations' => $openReconciliations,
                    'legacy_unmeasured_orders' => $legacyUnmeasuredOrders,
                    'undated_delivered_orders' => $undatedDeliveredOrders,
                    'tax_status' => 'unconfigured',
                ],
            ];
        });

        return response()->json(array_merge(['tenant' => $tenantId], $data));
    }
}
