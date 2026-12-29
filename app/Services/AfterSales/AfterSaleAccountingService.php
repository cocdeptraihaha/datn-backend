<?php

namespace App\Services\AfterSales;

use App\Models\AfterSaleRequest;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\OrderServiceRequest;
use App\Support\Money;
use App\Support\OrderRequestData;
use Illuminate\Support\Collection;

class AfterSaleAccountingService
{
    public function paidDong(Order $order): int
    {
        if ($order->financial_status === 'pending') {
            return 0;
        }

        if ($order->payment_method === 'cod') {
            if ($order->cod_remitted_dong !== null) {
                return (int) $order->cod_remitted_dong;
            }

            if ($order->cod_collected_dong !== null) {
                return (int) $order->cod_collected_dong;
            }
        }

        if ($order->payment_method === 'banking') {
            $payment = BankHubPayment::query()->find($order->id);

            if ($payment !== null && $payment->paid_at !== null) {
                return (int) $payment->amount_vnd;
            }
        }

        return $order->grandTotalDong();
    }

    public function isPaid(Order $order): bool
    {
        return in_array((string) $order->financial_status, ['paid', 'partially_refunded'], true)
            && $this->paidDong($order) > 0;
    }

    public function lineNetDong(OrderItem $item): int
    {
        $net = (int) ($item->line_net_dong ?? 0);
        $totalDong = max(0, Money::centsToDong(Money::toCents((string) ($item->total ?? '0'))));
        $discount = max(0, (int) ($item->discount_dong ?? 0));
        $paid = max(0, $totalDong - $discount);

        if ($net > 0) {
            return min($net, $paid);
        }

        if ($net < 0 || $discount > 0) {
            // A zero net with a recorded discount is not a missing snapshot.
            // Never refund a free line (or over-credit inconsistent metadata).
            return 0;
        }

        // The migration added both fields with a zero default. Older paid
        // rows can lack both snapshots; use their persisted gross total,
        // never reconstruct money from a catalogue/unit price.
        return $paid;
    }

    public function linePaidForQuantity(OrderItem $item, int $quantity): int
    {
        $purchased = (int) $item->quantity;

        if ($quantity <= 0 || $purchased <= 0) {
            return 0;
        }

        $quantity = min($quantity, $purchased);

        return intdiv($this->lineNetDong($item) * $quantity, $purchased);
    }

    /**
     * @param  array<int, int>  $quantities  order_item_id => quantity
     */
    public function maxRefundForItemQuantities(Order $order, array $quantities): int
    {
        $items = $this->orderItems($order)->keyBy('id');
        $total = 0;

        foreach ($quantities as $orderItemId => $quantity) {
            $item = $items->get((int) $orderItemId);

            if ($item !== null) {
                $total += $this->linePaidForQuantity($item, (int) $quantity);
            }
        }

        return $total;
    }

    /**
     * @return array<int, array{in_progress:int, processed:int}>
     */
    public function afterSaleQuantityBreakdown(Order $order, ?int $excludeRequestId = null): array
    {
        $rows = AfterSaleRequest::query()
            ->where('order_id', $order->id)
            ->when($excludeRequestId !== null, fn ($query) => $query->where('id', '!=', $excludeRequestId))
            ->whereIn('status', AfterSaleRequest::CONSUMING_STATUSES)
            ->with('items:id,after_sale_request_id,order_item_id,quantity,received_quantity')
            ->get();

        $breakdown = [];

        foreach ($rows as $request) {
            $bucket = $request->status === AfterSaleRequest::STATUS_COMPLETED ? 'processed' : 'in_progress';

            foreach ($request->items as $line) {
                $id = (int) $line->order_item_id;
                $breakdown[$id] ??= ['in_progress' => 0, 'processed' => 0];
                $quantity = (int) $line->quantity;
                if ($request->status === AfterSaleRequest::STATUS_COMPLETED
                    && $request->type === AfterSaleRequest::TYPE_RETURN_REFUND
                    && $line->received_quantity !== null) {
                    $quantity = max(0, min($quantity, (int) $line->received_quantity));
                }
                $breakdown[$id][$bucket] += $quantity;
            }
        }

        return $breakdown;
    }

    /**
     * @return array<int, int>
     */
    public function legacyOrderReturnQuantities(Order $order): array
    {
        $items = $this->orderItems($order);
        $returns = OrderReturn::query()->where('order_id', $order->id)->get();

        return OrderRequestData::returnedQuantities($items, $returns);
    }

    /**
     * @return array<int, int>
     */
    public function pendingLegacyServiceRequestQuantities(Order $order): array
    {
        $requests = OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->where('type', OrderServiceRequest::TYPE_RETURN)
            ->where('status', OrderServiceRequest::STATUS_PENDING)
            ->get();
        $quantities = [];

        foreach ($requests as $serviceRequest) {
            foreach (($serviceRequest->items ?? []) as $line) {
                $id = (int) ($line['order_item_id'] ?? 0);
                $quantities[$id] = ($quantities[$id] ?? 0) + (int) ($line['quantity'] ?? 0);
            }
        }

        return $quantities;
    }

    /**
     * @return array<int, array{purchased:int, in_progress:int, processed:int, eligible:int}>
     */
    public function eligibleQuantities(Order $order, ?int $excludeRequestId = null): array
    {
        $items = $this->orderItems($order);
        $afterSale = $this->afterSaleQuantityBreakdown($order, $excludeRequestId);
        $legacyReturns = $this->legacyOrderReturnQuantities($order);
        $legacyPending = $this->pendingLegacyServiceRequestQuantities($order);
        $result = [];

        foreach ($items as $item) {
            $id = (int) $item->id;
            $purchased = (int) $item->quantity;
            $inProgress = ($afterSale[$id]['in_progress'] ?? 0) + ($legacyPending[$id] ?? 0);
            $processed = ($afterSale[$id]['processed'] ?? 0) + ($legacyReturns[$id] ?? 0);
            $result[$id] = [
                'purchased' => $purchased,
                'in_progress' => $inProgress,
                'processed' => $processed,
                'eligible' => max(0, $purchased - $inProgress - $processed),
            ];
        }

        return $result;
    }

    /**
     * @return array<int, int>
     */
    public function afterSaleConsumedQuantities(Order $order, ?int $excludeRequestId = null): array
    {
        $afterSale = $this->afterSaleQuantityBreakdown($order, $excludeRequestId);
        $legacyPending = $this->pendingLegacyServiceRequestQuantities($order);
        $consumed = [];

        foreach ($afterSale as $id => $counts) {
            $consumed[$id] = $consumed[$id] ?? 0;
            $consumed[$id] += $counts['in_progress'] + $counts['processed'];
        }

        foreach ($legacyPending as $id => $quantity) {
            $consumed[$id] = ($consumed[$id] ?? 0) + $quantity;
        }

        return $consumed;
    }

    /**
     * @return array{paid_dong:int, confirmed_dong:int, held_dong:int, refundable_dong:int}
     */
    public function refundTotals(Order $order, ?int $excludeRequestId = null): array
    {
        $paid = $this->paidDong($order);
        $excludedRefundId = null;

        if ($excludeRequestId !== null) {
            $excludedRefundId = AfterSaleRequest::query()->whereKey($excludeRequestId)->value('refund_id');
        }

        $refunds = OrderRefund::query()->where('order_id', $order->id)->get([
            'id', 'status', 'amount_dong', 'after_sale_request_id',
        ]);
        $confirmed = 0;
        $held = 0;

        foreach ($refunds as $refund) {
            $isExcluded = $excludeRequestId !== null
                && ((int) $refund->after_sale_request_id === $excludeRequestId
                    || ($excludedRefundId !== null && (int) $refund->id === (int) $excludedRefundId));

            if ($isExcluded) {
                continue;
            }

            if ($refund->status === OrderRefund::CONFIRMED) {
                $confirmed += (int) $refund->amount_dong;
            } elseif (in_array($refund->status, [OrderRefund::PENDING, OrderRefund::APPROVED], true)) {
                $held += (int) $refund->amount_dong;
            }
        }

        $held += $this->requestLevelHeldDong($order, $excludeRequestId);

        return [
            'paid_dong' => $paid,
            'confirmed_dong' => $confirmed,
            'held_dong' => $held,
            'refundable_dong' => max(0, $paid - $confirmed - $held),
        ];
    }

    public function requestLevelHeldDong(Order $order, ?int $excludeRequestId = null): int
    {
        $requestHolds = AfterSaleRequest::query()
            ->where('order_id', $order->id)
            ->whereIn('type', AfterSaleRequest::REFUND_TYPES)
            ->whereNull('refund_id')
            ->whereNotIn('status', [
                AfterSaleRequest::STATUS_REJECTED,
                AfterSaleRequest::STATUS_CANCELLED,
                AfterSaleRequest::STATUS_COMPLETED,
            ])
            ->when($excludeRequestId !== null, fn ($query) => $query->where('id', '!=', $excludeRequestId))
            ->get(['approved_amount_dong', 'requested_amount_dong']);

        $held = 0;

        foreach ($requestHolds as $hold) {
            $held += (int) ($hold->approved_amount_dong ?? $hold->requested_amount_dong ?? 0);
        }

        $held += (int) OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->where('type', OrderServiceRequest::TYPE_REFUND)
            ->where('status', OrderServiceRequest::STATUS_PENDING)
            ->sum('amount_dong');

        return $held;
    }

    /**
     * Confirmed monetary facts take precedence over a stale order status.
     * Pending/approved obligations are not equivalent to transferred money.
     *
     * @param  array{paid_dong:int, confirmed_dong:int, held_dong:int, refundable_dong:int}|null  $totals
     */
    public function isFullyRefunded(Order $order, ?array $totals = null): bool
    {
        $totals ??= $this->refundTotals($order);

        return $totals['paid_dong'] > 0 && $totals['confirmed_dong'] >= $totals['paid_dong'];
    }

    public function availableRefundDong(Order $order, ?int $excludeRequestId = null): int
    {
        return $this->refundTotals($order, $excludeRequestId)['refundable_dong'];
    }

    /** @return array{max_received_dong:int, available_dong:int} */
    public function receivedRefundLimits(Order $order, AfterSaleRequest $request): array
    {
        $received = [];
        foreach ($request->items()->get() as $item) {
            $received[(int) $item->order_item_id] = (int) ($item->received_quantity ?? 0);
        }

        return [
            'max_received_dong' => $this->maxRefundForItemQuantities($order, $received),
            'available_dong' => $this->availableRefundDong($order, $request->id),
        ];
    }

    public function isSandbox(Order $order): bool
    {
        if ($order->payment_method !== 'banking') {
            return false;
        }

        return BankHubPayment::query()->where('order_id', $order->id)->exists();
    }

    /**
     * @return Collection<int, OrderItem>
     */
    private function orderItems(Order $order)
    {
        return $order->relationLoaded('items') ? $order->items : $order->items()->get();
    }
}
