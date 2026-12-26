<?php

namespace App\Services\Reporting;

use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Support\LocalDateBounds;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Shared merchant reporting logic used by both the admin dashboard endpoint
 * and the merchant AI assistant so monetary totals, boundaries and rankings match.
 * Callers explicitly select whether order counts include cancellations.
 */
class MerchantReportService
{
    public const GROUP_BY = ReportDateRange::GROUP_BY;

    private const TOP_PRODUCT_LIMIT = 5;

    /**
     * Resolve an inclusive Vietnam calendar range and its previous comparison window.
     *
     * @return array{from: string, to: string, group_by: string, days: int, label: string, previous_from: string, previous_to: string, previous_label: string, start: string, end: string, prev_start: string, prev_end: string}
     */
    public function resolveRange(string $from, string $to, string $groupBy = 'day'): array
    {
        $range = ReportDateRange::resolve($from, $to, $groupBy);

        return [
            'from' => $range['from'],
            'to' => $range['to'],
            'group_by' => $groupBy,
            'days' => $range['days'],
            'label' => $range['label'],
            'previous_from' => $range['previous_from'],
            'previous_to' => $range['previous_to'],
            'previous_label' => $range['previous_label'],
            'start' => $range['start'],
            'end' => $range['end'],
            'prev_start' => $range['prev_start'],
            'prev_end' => $range['prev_end'],
        ];
    }

    /**
     * Full merchant dashboard payload for an inclusive Vietnam calendar range.
     *
     * @return array<string, mixed>
     */
    public function dashboard(string $from, string $to, string $groupBy = 'day'): array
    {
        $range = $this->resolveRange($from, $to, $groupBy);
        $currentRangeLabel = $range['label'];
        $groupLabel = self::groupLabel($groupBy);

        $currentRevenue = $this->revenueBetween($range['start'], $range['end']);
        $previousRevenue = $this->revenueBetween($range['prev_start'], $range['prev_end']);
        $currentOrders = $this->ordersCountBetween($range['start'], $range['end']);
        $previousOrders = $this->ordersCountBetween($range['prev_start'], $range['prev_end']);
        $currentCustomers = $this->newCustomersBetween($range['start'], $range['end']);
        $previousCustomers = $this->newCustomersBetween($range['prev_start'], $range['prev_end']);

        $currentLowStock = $this->lowStockCount();

        $measures = $this->measures($range);
        $prevReceipt = $this->receiptsBetween($range['prev_start'], $range['prev_end']);
        $currentReceipt = $measures['real_receipt_dong'];
        $previousReceipt = $prevReceipt['real'];

        $revenueTrend = $this->trend(
            $range['from'],
            $range['to'],
            $groupBy,
            $range['start'],
            $range['end'],
            false,
            includeCancelledOrders: true,
        );

        $customerTrend = $this->customerTrend(
            $range['from'],
            $range['to'],
            $groupBy,
            $range['start'],
            $range['end'],
        );

        // Keep the chart in the selected order-creation period; the action
        // queue stays a snapshot of the current shop, regardless of filters.
        $statusCounts = array_replace(
            array_fill_keys(['open', 'confirmed', 'completed', 'cancelled'], 0),
            $this->orderStatusCountsBetween($range['start'], $range['end']),
        );

        $actionCounts = [
            'open_orders' => $this->openOrdersCount(),
            'low_stock_items' => $currentLowStock,
            'low_stock_threshold' => InventoryLevel::LOW_STOCK_THRESHOLD,
            'open_reconciliations' => $measures['open_reconciliations'],
        ];

        $recentOrders = Order::query()
            ->latest('created_at')
            ->latest('id')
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

        $topProducts = $this->topProducts($range['start'], $range['end'], false, self::TOP_PRODUCT_LIMIT);

        return [
            'range' => [
                'from' => $range['from'],
                'to' => $range['to'],
                'group_by' => $groupBy,
                'group_label' => $groupLabel,
                'days' => $range['days'],
                'label' => $currentRangeLabel,
                'previous_from' => $range['previous_from'],
                'previous_to' => $range['previous_to'],
                'previous_label' => $range['previous_label'],
            ],
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'action_counts' => $actionCounts,
            'kpis' => [
                'total_revenue' => $this->compareKpi($currentRevenue, $previousRevenue),
                'total_orders' => $this->compareKpi($currentOrders, $previousOrders),
                'total_customers' => $this->compareKpi($currentCustomers, $previousCustomers),
                'total_receipts' => $this->compareKpi($currentReceipt, $previousReceipt),
                // Compatibility for callers of the old snapshot key; no
                // fictitious previous stock value or percentage.
                'low_stock_items' => ['value' => $currentLowStock, 'change' => null],
            ],
            'revenue_trend' => $revenueTrend,
            'customer_trend' => $customerTrend,
            'status_counts' => $statusCounts,
            'recent_orders' => $recentOrders,
            'top_products' => $topProducts,
            // Authoritative measures (whole đồng) that the UI must label
            // exactly: booked != goods handed over != money received.
            'measures' => $measures,
        ];
    }

    /**
     * @return array{value: int|float, previous_value: int|float, change: float|null}
     */
    private function compareKpi(int|float $current, int|float $previous): array
    {
        return [
            'value' => $current,
            'previous_value' => $previous,
            // A percentage relative to zero is undefined.
            'change' => $previous > 0 ? round((($current - $previous) / $previous) * 100, 2) : null,
        ];
    }

    public function revenueBetween(string $start, string $end, bool $inclusiveEnd = false): float
    {
        return (float) $this->orderQueryBetween($start, $end, $inclusiveEnd)
            ->where('status', '!=', 'cancelled')
            ->sum('grand_total');
    }

    public function ordersCountBetween(string $start, string $end, bool $inclusiveEnd = false): int
    {
        return (int) $this->orderQueryBetween($start, $end, $inclusiveEnd)->count();
    }

    public function nonCancelledOrdersCountBetween(string $start, string $end, bool $inclusiveEnd = false): int
    {
        return (int) $this->orderQueryBetween($start, $end, $inclusiveEnd)
            ->where('status', '!=', 'cancelled')
            ->count();
    }

    /**
     * @return array<string, int> Status counts keyed by status, sorted by status.
     */
    public function orderStatusCountsBetween(string $start, string $end, bool $inclusiveEnd = false): array
    {
        $rows = $this->orderQueryBetween($start, $end, $inclusiveEnd)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->orderBy('status')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->status] = (int) $row->aggregate;
        }

        ksort($counts);

        return $counts;
    }

    public function newCustomersBetween(string $start, string $end): int
    {
        return (int) Customer::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->count();
    }

    /**
     * @return array<int, array{product_name: string, total_sold: int, revenue: float}>
     */
    public function topProducts(string $start, string $end, bool $inclusiveEnd = false, int $limit = self::TOP_PRODUCT_LIMIT): array
    {
        $operator = $inclusiveEnd ? '<=' : '<';

        $rows = OrderItem::query()
            ->select('product_name', DB::raw('SUM(quantity) as total_sold'), DB::raw('SUM(total) as revenue'))
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', '!=', 'cancelled')
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', $operator, $end)
            ->groupBy('product_name')
            ->orderByDesc('total_sold')
            ->orderBy('product_name')
            ->limit($limit)
            ->get();

        return $rows->map(fn ($row): array => [
            'product_name' => (string) $row->product_name,
            'total_sold' => (int) $row->getAttribute('total_sold'),
            'revenue' => (float) $row->getAttribute('revenue'),
        ])->all();
    }

    /**
     * Gap-filled revenue/orders trend for the selected grouping.
     *
     * @return array<int, array{date: string, label: string, revenue: float, orders: int}>
     */
    public function trend(string $from, string $to, string $groupBy, string $start, string $end, bool $inclusiveEnd = false, bool $includeCancelledOrders = false): array
    {
        ReportDateRange::assertSupported($from, $to, $groupBy);

        $expression = $this->localDateExpression('created_at');
        $operator = $inclusiveEnd ? '<=' : '<';

        $ordersExpression = $includeCancelledOrders ? 'COUNT(*)' : "SUM(CASE WHEN status <> 'cancelled' THEN 1 ELSE 0 END)";
        $rows = Order::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', $operator, $end)
            ->selectRaw(
                $expression.' as bucket_date, '.$ordersExpression." as orders, SUM(CASE WHEN status <> 'cancelled' THEN grand_total ELSE 0 END) as revenue",
            )
            ->groupByRaw($expression)
            ->get();

        $buckets = $this->emptyBuckets($from, $to, $groupBy);

        foreach ($rows as $row) {
            $bucketDate = (string) $row->getAttribute('bucket_date');

            if ($bucketDate === '') {
                continue;
            }

            $key = $this->bucketKey($bucketDate, $groupBy);

            if (! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['revenue'] += (float) $row->getAttribute('revenue');
            $buckets[$key]['orders'] += (int) $row->getAttribute('orders');
        }

        return array_values($buckets);
    }

    /**
     * Gap-filled new customer trend for the selected grouping.
     *
     * @return array<int, array{date: string, label: string, total: int}>
     */
    public function customerTrend(string $from, string $to, string $groupBy, string $start, string $end): array
    {
        ReportDateRange::assertSupported($from, $to, $groupBy);

        $expression = $this->localDateExpression('created_at');

        $rows = Customer::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw($expression.' as bucket_date, COUNT(*) as total')
            ->groupByRaw($expression)
            ->get();

        $buckets = [];

        foreach ($this->emptyBuckets($from, $to, $groupBy) as $key => $bucket) {
            $buckets[$key] = [
                'date' => $bucket['date'],
                'label' => $bucket['label'],
                'total' => 0,
            ];
        }

        foreach ($rows as $row) {
            $bucketDate = (string) $row->getAttribute('bucket_date');

            if ($bucketDate === '') {
                continue;
            }

            $key = $this->bucketKey($bucketDate, $groupBy);

            if (isset($buckets[$key])) {
                $buckets[$key]['total'] += (int) $row->getAttribute('total');
            }
        }

        return array_values($buckets);
    }

    /**
     * @return array<int, array{date: string, label: string, revenue: float, orders: int}>
     */
    public function monthlySeries(int $year, bool $includeCancelledOrders = false): array
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);

        return $this->trend(
            $from,
            $to,
            'month',
            LocalDateBounds::startOfDayUtc($from),
            LocalDateBounds::nextDayStartUtc($to),
            false,
            $includeCancelledOrders,
        );
    }

    public static function groupLabel(string $groupBy): string
    {
        return match ($groupBy) {
            'month' => 'tháng',
            'quarter' => 'quý',
            'year' => 'năm',
            default => 'ngày',
        };
    }

    public static function isValidDate(string $value): bool
    {
        return ReportDateRange::isValidDate($value);
    }

    public static function formatRangeLabel(string $from, string $to): string
    {
        return ReportDateRange::formatRangeLabel($from, $to);
    }

    // These current-state aggregates are intentionally independent methods.
    // A scoped AI caller must not read inventory or financial fields merely
    // because another section of the dashboard uses them.
    public function openOrdersCount(): int
    {
        return Order::query()->awaitingConfirmation()->count();
    }

    public function lowStockCount(): int
    {
        return InventoryLevel::query()->lowStock()->count();
    }

    public function openReconciliationsCount(): int
    {
        return PaymentReconciliation::query()->open()->count();
    }

    public function codPendingRemittanceCount(): int
    {
        return Order::query()->pendingCodRemittance()->count();
    }

    public function codPendingRemittanceAmount(): int
    {
        return (int) Order::query()->pendingCodRemittance()->sum('cod_collected_dong');
    }

    /**
     * @return array{cod: int, bank: int, sandbox: int, real: int}
     */
    public function receiptsBetween(string $start, string $end, bool $inclusiveEnd = false): array
    {
        $operator = $inclusiveEnd ? '<=' : '<';
        $cod = (int) Order::query()
            ->whereNotNull('cod_remitted_at')
            ->where('cod_remitted_at', '>=', $start)
            ->where('cod_remitted_at', $operator, $end)
            ->sum('cod_remitted_dong');

        $events = PaymentEvent::query()
            ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', $operator, $end);

        $bank = (int) (clone $events)->where('is_sandbox', false)->sum('amount_dong');

        return [
            'cod' => $cod,
            'bank' => $bank,
            'sandbox' => (int) (clone $events)->where('is_sandbox', true)->sum('amount_dong'),
            'real' => $cod + $bank,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function measures(array $range): array
    {
        $start = $range['start'];
        $end = $range['end'];

        $bookedOrders = Order::query()
            ->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', $start)
            ->where('confirmed_at', '<', $end)
            ->where('status', '!=', 'cancelled')
            ->count();

        $goodsRevenueDong = (int) Order::query()
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '>=', $start)
            ->where('delivered_at', '<', $end)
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
        $receipts = $this->receiptsBetween($start, $end);
        $codRemittedDong = $receipts['cod'];
        $bankReceivedDong = $receipts['bank'];
        // Sandbox receipts are never added to the real receipt KPI.
        $sandboxReceivedDong = $receipts['sandbox'];

        $codPendingRemittanceDong = $this->codPendingRemittanceAmount();

        $refundEvents = OrderRefund::query()
            ->where('status', OrderRefund::CONFIRMED)
            ->where('confirmed_at', '>=', $start)
            ->where('confirmed_at', '<', $end)
            ->get(['amount_dong', 'is_sandbox']);
        $refundedDong = (int) $refundEvents
            ->where('is_sandbox', false)
            ->sum(fn (OrderRefund $refund): int => (int) $refund->amount_dong);
        $sandboxRefundedDong = (int) $refundEvents
            ->where('is_sandbox', true)
            ->sum(fn (OrderRefund $refund): int => (int) $refund->amount_dong);

        $legacyCutoff = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $start, 'UTC')
            ->subMonths(6)
            ->format('Y-m-d H:i:s');

        $legacyUnmeasuredOrders = Order::query()
            ->whereNull('confirmed_at')
            ->where('created_at', '<', $legacyCutoff)
            ->count();

        $sandboxOrders = Order::query()
            ->where('payment_method', 'banking')
            ->whereHas('bankHubPayment')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->count();

        $openReconciliations = $this->openReconciliationsCount();

        return [
            'window_days' => $range['days'],
            'booked_orders' => $bookedOrders,
            'goods_revenue_dong' => $goodsRevenueDong,
            'refunded_dong' => $refundedDong,
            'sandbox_refunded_dong' => $sandboxRefundedDong,
            'net_goods_revenue_dong' => max(0, $goodsRevenueDong - $refundedDong),
            'handover_rule' => 'goods value (subtotal minus discounts, excluding shipping) counted when delivered_at is stamped; cancelled excluded; confirmed real refunds in the window are deducted from net_goods_revenue_dong',
            'real_receipt_dong' => $receipts['real'],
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
        ];
    }

    private function orderQueryBetween(string $start, string $end, bool $inclusiveEnd)
    {
        $operator = $inclusiveEnd ? '<=' : '<';

        return Order::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', $operator, $end);
    }

    private function localDateExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "to_char({$column} + interval '7 hours', 'YYYY-MM-DD')",
            'sqlite' => "date({$column}, '+7 hours')",
            default => "DATE({$column})",
        };
    }

    /**
     * @return array<string, array{date: string, label: string, revenue: float, orders: int}>
     */
    private function emptyBuckets(string $from, string $to, string $groupBy): array
    {
        $fromDate = CarbonImmutable::createFromFormat('!Y-m-d', $from, LocalDateBounds::TIMEZONE)->startOfDay();
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, LocalDateBounds::TIMEZONE)->startOfDay();
        $cursor = match ($groupBy) {
            'month' => $fromDate->startOfMonth(),
            'quarter' => $fromDate->startOfQuarter(),
            'year' => $fromDate->startOfYear(),
            default => $fromDate,
        };
        $buckets = [];

        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m-d');
            $buckets[$key] = [
                'date' => $key,
                'label' => $this->bucketLabel($key, $groupBy),
                'revenue' => 0.0,
                'orders' => 0,
            ];

            $cursor = match ($groupBy) {
                'month' => $cursor->addMonthNoOverflow(),
                'quarter' => $cursor->addMonthsNoOverflow(3),
                'year' => $cursor->addYearNoOverflow(),
                default => $cursor->addDay(),
            };
        }

        return $buckets;
    }

    private function bucketKey(string $date, string $groupBy): string
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, LocalDateBounds::TIMEZONE)->startOfDay();

        return match ($groupBy) {
            'month' => $parsed->startOfMonth()->format('Y-m-d'),
            'quarter' => $parsed->startOfQuarter()->format('Y-m-d'),
            'year' => $parsed->startOfYear()->format('Y-m-d'),
            default => $parsed->format('Y-m-d'),
        };
    }

    private function bucketLabel(string $bucketStart, string $groupBy): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $bucketStart, LocalDateBounds::TIMEZONE);

        return match ($groupBy) {
            'month' => $date->format('m/Y'),
            'quarter' => 'Q'.$date->quarter.'/'.$date->format('Y'),
            'year' => $date->format('Y'),
            default => $date->format('d/m'),
        };
    }
}
