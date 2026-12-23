<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderReturn;
use App\Models\PaymentEvent;
use App\Services\AfterSales\AfterSaleAccountingService;
use App\Services\Tenant\DashboardCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class OrderRefundService
{
    public function requestRefund(int $orderId, int $actorId, int $amountDong, string $reason, ?int $returnId = null): OrderRefund
    {
        return DB::transaction(function () use ($orderId, $actorId, $amountDong, $reason, $returnId) {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if (! in_array((string) $order->financial_status, ['paid', 'partially_refunded'], true)) {
                throw new CheckoutException('order_not_paid', 'Chỉ đơn đã thanh toán mới có thể lập yêu cầu hoàn tiền.');
            }

            if ($returnId !== null) {
                $orderReturn = OrderReturn::query()->find($returnId);

                if ($orderReturn === null || (int) $orderReturn->order_id !== (int) $order->id) {
                    throw new CheckoutException('invalid_return', 'Phiếu trả hàng không thuộc đơn này.');
                }
            }

            $paidDong = $this->paidDong($order);

            if ($paidDong <= 0) {
                throw new CheckoutException('no_paid_amount', 'Đơn chưa có số tiền thực thu để hoàn.');
            }

            $reservedDong = (int) OrderRefund::query()
                ->where('order_id', $order->id)
                ->whereIn('status', [OrderRefund::PENDING, OrderRefund::APPROVED, OrderRefund::CONFIRMED])
                ->sum('amount_dong');

            $accounting = app(AfterSaleAccountingService::class);
            $alreadyHeld = $reservedDong + $accounting->requestLevelHeldDong($order);

            if ($amountDong > $paidDong - $alreadyHeld) {
                throw new CheckoutException(
                    'refund_exceeds_paid',
                    'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.',
                    [
                        'paid_dong' => $paidDong,
                        'reserved_dong' => $alreadyHeld,
                        'available_dong' => max(0, $paidDong - $alreadyHeld),
                    ],
                );
            }

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'return_id' => $returnId,
                'amount_dong' => $amountDong,
                'reason' => $reason,
                'status' => OrderRefund::PENDING,
                'is_sandbox' => $this->isSandbox($order),
                'requested_by' => $actorId,
            ]);

            $this->audit($refund, 'refund_requested', $actorId, 'attestation', null, $reason);

            return $refund->fresh();
        });
    }

    public function approve(int $refundId, int $actorId): OrderRefund
    {
        return DB::transaction(function () use ($refundId, $actorId) {
            $refund = OrderRefund::query()->lockForUpdate()->findOrFail($refundId);

            $this->assertNotAfterSaleManaged($refund);

            if ($refund->status !== OrderRefund::PENDING) {
                throw new CheckoutException('invalid_refund_state', 'Chỉ yêu cầu đang chờ duyệt mới có thể duyệt.');
            }

            $refund->update([
                'status' => OrderRefund::APPROVED,
                'approved_by' => $actorId,
                'approved_at' => now(),
            ]);

            $this->audit($refund->fresh(), 'refund_approved', $actorId, 'attestation', null, null);

            return $refund->fresh();
        });
    }

    public function reject(int $refundId, int $actorId, string $reason): OrderRefund
    {
        return DB::transaction(function () use ($refundId, $actorId, $reason) {
            $refund = OrderRefund::query()->lockForUpdate()->findOrFail($refundId);

            $this->assertNotAfterSaleManaged($refund);

            if (! in_array($refund->status, [OrderRefund::PENDING, OrderRefund::APPROVED], true)) {
                throw new CheckoutException('invalid_refund_state', 'Yêu cầu hoàn tiền này không thể từ chối.');
            }

            $refund->update([
                'status' => OrderRefund::REJECTED,
                'rejected_by' => $actorId,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $this->audit($refund->fresh(), 'refund_rejected', $actorId, 'attestation', null, $reason);

            return $refund->fresh();
        });
    }

    public function confirm(int $refundId, int $actorId, string $reference, string $proofNote): OrderRefund
    {
        $reference = trim($reference);
        $proofNote = trim($proofNote);

        if ($reference === '') {
            throw new CheckoutException('invalid_reference', 'Mã tham chiếu hoàn tiền không được để trống.');
        }

        if ($proofNote === '') {
            throw new CheckoutException('invalid_proof_note', 'Ghi chú chứng từ hoàn tiền không được để trống.');
        }

        try {
            return DB::transaction(function () use ($refundId, $actorId, $reference, $proofNote) {
                $refund = OrderRefund::query()->lockForUpdate()->findOrFail($refundId);

                $this->assertNotAfterSaleManaged($refund);

                if ($refund->status !== OrderRefund::APPROVED) {
                    throw new CheckoutException('invalid_refund_state', 'Chỉ yêu cầu đã duyệt mới có thể xác nhận hoàn tiền.');
                }

                $order = Order::query()->lockForUpdate()->findOrFail($refund->order_id);
                $paidDong = $this->paidDong($order);

                $duplicate = OrderRefund::query()
                    ->where('reference', $reference)
                    ->where('id', '!=', $refund->id)
                    ->exists();

                if ($duplicate) {
                    throw new CheckoutException('duplicate_reference', 'Mã tham chiếu hoàn tiền đã được sử dụng.', [], 409);
                }

                $confirmedDong = (int) OrderRefund::query()
                    ->where('order_id', $order->id)
                    ->where('status', OrderRefund::CONFIRMED)
                    ->where('id', '!=', $refund->id)
                    ->sum('amount_dong');

                if ($confirmedDong + (int) $refund->amount_dong > $paidDong) {
                    throw new CheckoutException(
                        'refund_exceeds_paid',
                        'Số tiền hoàn vượt quá số tiền đã thu.',
                        [
                            'paid_dong' => $paidDong,
                            'confirmed_dong' => $confirmedDong,
                            'requested_dong' => (int) $refund->amount_dong,
                        ],
                    );
                }

                $refund->update([
                    'status' => OrderRefund::CONFIRMED,
                    'confirmed_by' => $actorId,
                    'confirmed_at' => now(),
                    'reference' => $reference,
                    'proof_note' => $proofNote,
                ]);

                $fresh = $refund->fresh();

                $this->audit(
                    $fresh,
                    'refund_confirmed',
                    $actorId,
                    'refund_proof',
                    $reference,
                    $proofNote,
                );

                // The notice is written inside the same transaction so a notice
                // failure cannot leave a confirmed refund without its audit notice.
                app(PaymentNoticeService::class)->notify($order, 'refunded', (string) $fresh->id);
                DashboardCache::forgetAfterCommit();

                return $fresh;
            });
        } catch (UniqueConstraintViolationException) {
            throw new CheckoutException('duplicate_reference', 'Mã tham chiếu hoàn tiền đã được sử dụng.', [], 409);
        }
    }

    public function paidDong(Order $order): int
    {
        if (! in_array((string) $order->financial_status, ['paid', 'partially_refunded', 'refunded'], true)) {
            return 0;
        }

        return app(AfterSaleAccountingService::class)->paidDong($order);
    }

    public function isSandbox(Order $order): bool
    {
        if ($order->payment_method !== 'banking') {
            return false;
        }

        if (PaymentEvent::query()
            ->where('order_id', $order->id)
            ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
            ->where('is_sandbox', true)
            ->exists()) {
            return true;
        }

        return BankHubPayment::query()->where('order_id', $order->id)->exists();
    }

    private function assertNotAfterSaleManaged(OrderRefund $refund): void
    {
        if ($refund->after_sale_request_id !== null) {
            throw new CheckoutException(
                'after_sale_refund_managed',
                'Phiếu hoàn tiền thuộc quy trình đổi trả / hoàn tiền; hãy xử lý tại mục Đổi trả / Hoàn tiền.',
                [],
                422,
            );
        }
    }

    private function audit(
        OrderRefund $refund,
        string $eventType,
        int $actorId,
        string $evidenceType,
        ?string $evidenceReference,
        ?string $note,
    ): void {
        PaymentEvent::create([
            'order_id' => $refund->order_id,
            'event_type' => $eventType,
            'actor_type' => 'user',
            'actor_id' => $actorId,
            'amount_dong' => (int) $refund->amount_dong,
            'is_sandbox' => (bool) $refund->is_sandbox,
            'evidence_type' => $evidenceType,
            'evidence_reference' => $evidenceReference,
            'note' => $note,
            'meta' => [
                'refund_id' => $refund->id,
                'refund_status' => $refund->status,
            ],
            'occurred_at' => now(),
        ]);
    }
}
