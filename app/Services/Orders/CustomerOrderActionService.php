<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\OrderServiceRequest;
use App\Services\Inventory\InventoryService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Support\Facades\DB;

class CustomerOrderActionService
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
        private readonly InventoryService $inventory,
        private readonly OrderServiceRequestService $requests,
    ) {}

    public function actions(Order $order): array
    {
        $order->loadMissing('items');

        $pendingReturnItemIds = $this->requests->pendingReturnItemIds($order);
        $returnableItems = array_values(array_filter(
            $this->requests->returnableItems($order),
            fn (array $line): bool => ! isset($pendingReturnItemIds[$line['order_item_id']]),
        ));

        $refundable = $this->requests->refundableDong($order);
        $serviceRequests = OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->get();
        $returns = OrderReturn::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
        $refunds = OrderRefund::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        return [
            'can_cancel' => $this->cancelBlocker($order) === null,
            'can_request_return' => $order->fulfillment_status === 'delivered'
                && $order->status !== 'cancelled'
                && $returnableItems !== [],
            'can_request_refund' => $order->financial_status === 'paid'
                && $refundable > 0
                && ! $this->requests->hasPending($order, OrderServiceRequest::TYPE_REFUND),
            'refundable_dong' => $refundable,
            'requests' => $serviceRequests->map(fn (OrderServiceRequest $request) => $request->toApiArray())->all(),
            'returns' => $returns->map(fn (OrderReturn $return): array => [
                'id' => $return->id,
                'status' => $return->status,
                'created_at' => $return->created_at?->toIso8601String(),
                'items' => $return->items,
            ])->all(),
            'refunds' => $refunds->map(fn (OrderRefund $refund): array => [
                'id' => $refund->id,
                'status' => $refund->status,
                'created_at' => $refund->created_at?->toIso8601String(),
                'amount_dong' => $refund->amount_dong,
            ])->all(),
            'returnable_items' => $returnableItems,
        ];
    }

    public function cancel(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->load('items');

            $blocker = $this->cancelBlocker($locked);

            if ($blocker !== null) {
                throw $blocker;
            }

            $this->lifecycle->apply($locked, ['status' => 'cancelled']);

            if (! $this->inventory->hasReservationHistory($locked)) {
                $this->inventory->restoreLegacyStock($locked);
            } else {
                $this->inventory->releaseForOrder($locked);
            }

            DashboardCache::forgetAfterCommit();

            return $locked->fresh(['items']);
        }, 5);
    }

    private function cancelBlocker(Order $order): ?CheckoutException
    {
        if ($order->status !== 'open' || $order->confirmed_at !== null || $order->cancelled_at !== null) {
            return new CheckoutException('cancel_not_open', 'Chỉ có thể hủy đơn đang mở chưa xác nhận.', [], 422);
        }

        if ($order->fulfillment_status !== 'unfulfilled' || $order->delivered_at !== null) {
            return new CheckoutException('cancel_after_dispatch', 'Không thể hủy đơn đã bắt đầu giao.', [], 422);
        }

        if ($order->vnpay_transaction_id !== null
            || $order->vnpay_paid_at !== null
            || $order->cod_remitted_at !== null
            || $order->cod_collected_dong !== null
            || $order->cod_remitted_dong !== null) {
            return new CheckoutException('cancel_after_payment', 'Đơn đã thanh toán hoặc đã ghi nhận thu tiền, không thể hủy.', [], 422);
        }

        $payment = BankHubPayment::query()->where('order_id', $order->id)->first();

        if ($payment !== null && ($payment->paid_at !== null || $payment->transaction_id !== null)) {
            return new CheckoutException('cancel_after_payment', 'Đơn đã thanh toán hoặc đã ghi nhận thu tiền, không thể hủy.', [], 422);
        }

        try {
            $this->lifecycle->assertStatusTransition($order, 'cancelled');
        } catch (CheckoutException $exception) {
            return $exception;
        }

        return null;
    }
}
