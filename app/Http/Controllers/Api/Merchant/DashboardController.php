<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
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

        $cacheKey = "tenant_{$tenantId}_dashboard_kpis_v5";

        $data = Cache::remember($cacheKey, 3600, function () {
            $now = Carbon::now();
            $thirtyDaysAgo = $now->copy()->subDays(30);
            $sixtyDaysAgo = $now->copy()->subDays(60);

            $bookedOrders = Order::whereNotNull('confirmed_at')
                ->where('confirmed_at', '>=', $thirtyDaysAgo)
                ->where('status', '!=', 'cancelled')
                ->count();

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

            $codPendingRemittanceDong = (int) Order::query()
                ->where('payment_method', 'cod')
                ->whereNotNull('cod_collected_at')
                ->whereNull('cod_remitted_at')
                ->get(['cod_collected_dong'])
                ->sum(fn (Order $order): int => (int) $order->cod_collected_dong);

            $refundEvents = OrderRefund::query()
                ->where('status', OrderRefund::CONFIRMED)
                ->where('confirmed_at', '>=', $thirtyDaysAgo)
                ->get(['amount_dong', 'is_sandbox']);
            $refundedDong = (int) $refundEvents
                ->where('is_sandbox', false)
                ->sum(fn (OrderRefund $refund): int => (int) $refund->amount_dong);
            $sandboxRefundedDong = (int) $refundEvents
                ->where('is_sandbox', true)
                ->sum(fn (OrderRefund $refund): int => (int) $refund->amount_dong);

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

            $currentOrders = Order::where('created_at', '>=', $thirtyDaysAgo)->count();
            $currentRevenue = Order::where('status', '!=', 'cancelled')->where('created_at', '>=', $thirtyDaysAgo)->sum('grand_total');
            $currentCustomers = Customer::where('created_at', '>=', $thirtyDaysAgo)->count();

            $prevOrders = Order::whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->count();
            $prevRevenue = Order::where('status', '!=', 'cancelled')->whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->sum('grand_total');
            $prevCustomers = Customer::whereBetween('created_at', [$sixtyDaysAgo, $thirtyDaysAgo])->count();

            $lowStockThreshold = 10;
            $currentLowStock = InventoryLevel::where('available', '<=', $lowStockThreshold)->count();
            $prevLowStock = $currentLowStock;

            $calcChange = fn ($current, $prev) => $prev > 0 ? round((($current - $prev) / $prev) * 100, 2) : ($current > 0 ? 100 : 0);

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

            $topProducts = OrderItem::select('product_name', DB::raw('SUM(quantity) as total_sold'), DB::raw('SUM(total) as revenue'))
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.status', '!=', 'cancelled')
                ->where('orders.created_at', '>=', $thirtyDaysAgo)
                ->groupBy('product_name')
                ->orderByDesc('total_sold')
                ->limit(5)
                ->get()
                ->toArray();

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

            $statusCounts = [
                'open' => Order::where('status', 'open')->count(),
                'confirmed' => Order::where('status', 'confirmed')->count(),
                'completed' => Order::where('status', 'completed')->count(),
                'cancelled' => Order::where('status', 'cancelled')->count(),
            ];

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
                    'refunded_dong' => $refundedDong,
                    'sandbox_refunded_dong' => $sandboxRefundedDong,
                    'net_goods_revenue_dong' => max(0, $goodsRevenueDong - $refundedDong),
                    'handover_rule' => 'goods value (subtotal minus discounts, excluding shipping) counted when delivered_at is stamped; cancelled excluded; confirmed real refunds in the window are deducted from net_goods_revenue_dong',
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
