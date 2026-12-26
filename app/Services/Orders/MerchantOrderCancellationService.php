<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Services\AfterSales\AfterSaleAccountingService;
use App\Services\Inventory\InventoryService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Support\Facades\DB;

/**
 * Merchant-only cancellation. The order lifecycle does not authorize an
 * already-paid cancellation by itself: the verified payment evidence and
 * outstanding refund obligation must be checked and written atomically here.
 */
class MerchantOrderCancellationService
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
        private readonly InventoryService $inventory,
        private readonly OrderRefundService $refunds,
        private readonly AfterSaleAccountingService $accounting,
    ) {}

    /**
     * UI preview only. The transaction must recheck every condition.
     *
     * @return array{allowed:bool,refund_dong:int,reason:?string,code:?string}
     */
    public function preview(Order $order): array
    {
        try {
            $payment = BankHubPayment::query()->find($order->id);
            $plan = $this->plan($order, $payment);

            return ['allowed' => true, 'refund_dong' => $plan['refund_dong'], 'reason' => null, 'code' => null];
        } catch (CheckoutException $exception) {
            return ['allowed' => false, 'refund_dong' => 0, 'reason' => $exception->getMessage(), 'code' => $exception->reason];
        }
    }

    /** @param array<string,mixed> $changes */
    public function cancel(int $orderId, int $actorId, array $changes): Order
    {
        return DB::transaction(function () use ($orderId, $actorId, $changes) {
            // Same lock order as the IPN settlement and payment expiry jobs.
            $payment = BankHubPayment::query()->where('order_id', $orderId)->lockForUpdate()->first();
            $order = Order::with('items')->lockForUpdate()->findOrFail($orderId);

            foreach (['financial_status', 'fulfillment_status'] as $axis) {
                if (isset($changes[$axis]) && $changes[$axis] !== $order->{$axis}) {
                    throw new CheckoutException('invalid_combined_transition', 'Không thể vừa hủy đơn vừa thay đổi trạng thái thanh toán hoặc giao hàng.');
                }
            }

            // Repeated clicks/retries never release reservations or create
            // refund obligations twice.
            if ($order->status === 'cancelled') {
                return $order;
            }

            $plan = $this->plan($order, $payment);

            if ($plan['refund_dong'] > 0) {
                $this->refunds->requestCancellationRefund(
                    $order,
                    $actorId,
                    $plan['paid_dong'],
                    $plan['refund_dong'],
                    $plan['is_sandbox'],
                );
            }

            $this->lifecycle->apply($order, ['status' => 'cancelled']);

            try {
                if (! $this->inventory->hasReservationHistory($order)) {
                    $this->inventory->restoreLegacyStock($order);
                } else {
                    $this->inventory->releaseForOrder($order);
                }
            } catch (\RuntimeException $exception) {
                if ($exception->getMessage() === 'RESERVATION_MISMATCH') {
                    throw new CheckoutException('cancel_inventory_conflict', 'Tồn kho giữ cho đơn không khớp. Chưa hủy đơn hay lập hoàn tiền; cần kiểm tra tồn kho.');
                }
                throw $exception;
            }

            DashboardCache::forgetAfterCommit();

            return $order;
        }, 5);
    }

    /**
     * @return array{refund_dong:int,paid_dong:int,is_sandbox:bool}
     */
    private function plan(Order $order, ?BankHubPayment $payment): array
    {
        if ($order->fulfillment_status !== 'unfulfilled' || $order->delivered_at !== null) {
            throw new CheckoutException('cancel_after_dispatch', 'Không thể hủy đơn đã bắt đầu giao hoặc đã bàn giao.');
        }

        if (! in_array($order->status, ['open', 'confirmed'], true)) {
            $this->lifecycle->assertStatusTransition($order, 'cancelled');
        }

        if ($order->financial_status === 'pending') {
            // An inconsistent received-payment marker cannot be treated as
            // unpaid. Pending unmatched/late deposits remain reconciliation
            // exceptions under the existing IPN workflow.
            if ($payment !== null && ($payment->paid_at !== null || $payment->transaction_id !== null)
                || PaymentEvent::query()->where('order_id', $order->id)->where('event_type', PaymentEvent::BANK_IPN_MATCHED)->exists()) {
                throw new CheckoutException('cancel_payment_state_conflict', 'Có dấu hiệu đã nhận tiền nhưng trạng thái chưa khớp. Cần đối soát trước khi hủy.');
            }
            $this->lifecycle->assertStatusTransition($order, 'cancelled');

            return ['paid_dong' => 0, 'refund_dong' => 0, 'is_sandbox' => false];
        }

        // Only the verified Bank Hub VietQR flow is supported by this action.
        // Never infer money received from grand_total or an operator's status.
        if ($order->payment_method !== 'banking') {
            $this->lifecycle->assertStatusTransition($order, 'cancelled');
            throw new CheckoutException('cancel_after_payment', 'Hủy đơn đã thu tiền qua phương thức này cần quy trình hoàn tiền riêng.');
        }
        if (! in_array((string) $order->financial_status, ['paid', 'partially_refunded', 'refunded'], true)
            || $payment === null || $payment->paid_at === null || $payment->transaction_id === null
            || trim((string) $payment->transaction_id) === '' || $payment->amount_vnd <= 0) {
            throw new CheckoutException('cancel_payment_evidence_missing', 'Chưa xác minh được giao dịch VietQR đã nhận. Cần đối soát trước khi hủy.');
        }

        $events = PaymentEvent::query()
            ->where('order_id', $order->id)
            ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
            ->get();
        $event = $events->first();
        if ($events->count() !== 1 || $event === null
            || $event->evidence_reference !== $payment->transaction_id
            || (int) $event->amount_dong !== (int) $payment->amount_vnd) {
            throw new CheckoutException('cancel_payment_evidence_missing', 'Bằng chứng IPN VietQR không khớp với khoản thu. Cần đối soát trước khi hủy.');
        }

        $this->lifecycle->assertStatusTransition($order, 'cancelled', verifiedMerchantBankCancellation: true);

        // Rejecting an unresolved prior hold after cancellation would leave
        // customer money without an outstanding obligation. Resolve it first
        // instead of silently relying on revocable pending amounts.
        $pendingRefund = OrderRefund::query()->where('order_id', $order->id)
            ->whereIn('status', [OrderRefund::PENDING, OrderRefund::APPROVED])->exists();
        if ($pendingRefund || $this->accounting->requestLevelHeldDong($order) > 0) {
            throw new CheckoutException('cancel_refund_in_progress', 'Đơn đang có yêu cầu hoàn tiền chưa hoàn tất. Hãy xử lý dứt điểm yêu cầu hiện có trước khi hủy để không trùng hoặc thiếu tiền hoàn.');
        }

        $paid = (int) $event->amount_dong;
        $confirmed = (int) OrderRefund::query()->where('order_id', $order->id)
            ->where('status', OrderRefund::CONFIRMED)->sum('amount_dong');
        if ($confirmed > $paid || ($order->financial_status === 'refunded' && $confirmed !== $paid)) {
            throw new CheckoutException('cancel_refund_state_conflict', 'Số tiền hoàn trước đó không khớp khoản tiền đã nhận. Cần đối soát trước khi hủy.');
        }

        return [
            'paid_dong' => $paid,
            'refund_dong' => $paid - $confirmed,
            'is_sandbox' => (bool) $event->is_sandbox,
        ];
    }
}
