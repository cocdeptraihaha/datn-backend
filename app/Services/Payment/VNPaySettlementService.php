<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\PaymentReconciliation;
use App\Services\Orders\PaymentNoticeService;
use Illuminate\Support\Facades\DB;

class VNPaySettlementService
{
    public function __construct(
        private readonly PaymentNoticeService $notices,
    ) {}

    /**
     * Settle a verified VNPay callback for one order.
     *
     * The order row lock serializes concurrent callbacks so the same
     * transaction only marks the order paid once; a different transaction on a
     * paid order or a non-pending order is recorded for reconciliation instead.
     *
     * @return array{state: string, order: Order}
     */
    public function settle(Order $order, string $transactionId, int $amountDong, string $responseCode): array
    {
        return DB::transaction(function () use ($order, $transactionId, $amountDong, $responseCode) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->financial_status === 'paid') {
                if ($locked->vnpay_transaction_id === $transactionId) {
                    return ['state' => 'replayed', 'order' => $locked];
                }

                $this->recordReconciliation($locked, 'duplicate', $transactionId, $amountDong, $responseCode);

                return ['state' => 'duplicate', 'order' => $locked];
            }

            if ($locked->status === 'cancelled' || $locked->financial_status !== 'pending') {
                $this->recordReconciliation($locked, 'order_not_pending', $transactionId, $amountDong, $responseCode);

                return ['state' => 'not_pending', 'order' => $locked];
            }

            $locked->update([
                'financial_status' => 'paid',
                'vnpay_transaction_id' => $transactionId,
                'vnpay_response_code' => $responseCode,
                'vnpay_paid_at' => now(),
            ]);

            $this->notices->notify($locked, 'paid', $transactionId);

            return ['state' => 'paid', 'order' => $locked];
        });
    }

    public function recordReconciliation(
        Order $order,
        string $issue,
        ?string $transactionId,
        ?int $received,
        string $responseCode,
    ): void {
        $exists = PaymentReconciliation::query()
            ->where('source', 'vnpay')
            ->where('issue', $issue)
            ->where('transaction_id', $transactionId)
            ->where('order_id', $order->id)
            ->exists();

        if ($exists) {
            return;
        }

        PaymentReconciliation::create([
            'order_id' => $order->id,
            'source' => 'vnpay',
            'issue' => $issue,
            'transaction_id' => $transactionId,
            'expected_dong' => $order->grandTotalDong(),
            'received_dong' => $received,
            'payload' => ['response_code' => $responseCode],
            'status' => PaymentReconciliation::OPEN,
        ]);
    }
}
