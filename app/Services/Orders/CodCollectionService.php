<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * COD money movements, kept separate from delivery state.
 *
 * "The customer paid the courier" and "the shop received the money" are two
 * different facts with their own evidence. Neither is inferred from the other,
 * and both write an append-only audit event.
 */
class CodCollectionService
{
    public function __construct(private readonly PaymentNoticeService $notices) {}

    /**
     * Record that the customer handed cash to the courier.
     */
    public function recordCustomerCollected(Order $order, int $actorId, ?int $amountDong = null, ?string $reference = null, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $actorId, $amountDong, $reference, $note) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_method !== 'cod') {
                throw new CheckoutException('not_cod_order', 'Chỉ đơn COD mới ghi nhận thu tiền khi giao hàng.');
            }

            if ($locked->status === 'cancelled') {
                throw new CheckoutException('order_cancelled', 'Đơn đã hủy không thể ghi nhận thu tiền.');
            }

            if ($locked->cod_collected_at !== null) {
                throw new CheckoutException('already_collected', 'Đơn này đã được ghi nhận khách đã trả tiền.');
            }

            if ($locked->financial_status === 'paid') {
                throw new CheckoutException('already_paid', 'Đơn đã ở trạng thái đã thanh toán.');
            }

            $expected = $this->expectedAmount($locked);
            $collected = $amountDong ?? $expected;

            if ($collected < 0) {
                throw new CheckoutException('amount_invalid', 'Số tiền thu không hợp lệ.');
            }

            // The evidence records the true amount. A shortfall is flagged for
            // reconciliation; it is never silently coerced to the full total.
            $locked->update([
                'cod_collected_at' => now(),
                'cod_collection_reference' => $reference,
                'cod_collected_dong' => $collected,
            ]);

            PaymentEvent::create([
                'order_id' => $locked->id,
                'event_type' => PaymentEvent::CUSTOMER_COLLECTED,
                'actor_type' => 'user',
                'actor_id' => $actorId,
                'amount_dong' => $collected,
                'evidence_type' => $reference === null ? 'attestation' : 'courier_reference',
                'evidence_reference' => $reference,
                'note' => $note,
                'meta' => ['expected_dong' => $expected, 'matches_order_total' => $collected === $expected],
                'occurred_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Record that the shop received the courier's remittance for this order.
     */
    public function recordMerchantRemitted(Order $order, int $actorId, ?int $amountDong = null, ?string $reference = null, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $actorId, $amountDong, $reference, $note) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_method !== 'cod') {
                throw new CheckoutException('not_cod_order', 'Chỉ đơn COD mới có bước đối soát remittance.');
            }

            if ($locked->cod_collected_at === null) {
                throw new CheckoutException('not_collected_yet', 'Chưa ghi nhận khách đã trả tiền cho đơn này.');
            }

            if ($locked->cod_remitted_at !== null) {
                throw new CheckoutException('already_remitted', 'Đơn này đã được ghi nhận shop nhận tiền.');
            }

            $collected = (int) $locked->cod_collected_dong;
            $remitted = $amountDong ?? $collected;

            if ($remitted < 0) {
                throw new CheckoutException('amount_invalid', 'Số tiền remittance không hợp lệ.');
            }

            if ($remitted !== $collected) {
                throw new CheckoutException(
                    'remittance_mismatch',
                    'Số tiền shop nhận không khớp số tiền đã thu từ khách.',
                    ['collected_dong' => $collected, 'remitted_dong' => $remitted],
                );
            }

            $locked->update([
                'cod_remitted_at' => now(),
                'cod_remittance_reference' => $reference,
                'cod_remitted_dong' => $remitted,
            ]);

            PaymentEvent::create([
                'order_id' => $locked->id,
                'event_type' => PaymentEvent::MERCHANT_REMITTED,
                'actor_type' => 'user',
                'actor_id' => $actorId,
                'amount_dong' => $remitted,
                'evidence_type' => $reference === null ? 'attestation' : 'bank_reference',
                'evidence_reference' => $reference,
                'note' => $note,
                'meta' => [
                    'expected_dong' => $this->expectedAmount($locked),
                    'collected_dong' => $collected,
                ],
                'occurred_at' => now(),
            ]);

            // Money is only "paid" once the shop has actually received it.
            $locked->update(['financial_status' => 'paid']);

            $this->notices->notify($locked, PaymentNotice::EVENT_PAID, $reference ?? 'COD-REMITTANCE-'.$locked->id);

            return $locked->fresh();
        });
    }

    /**
     * COD collected from the customer but not yet remitted to the shop.
     */
    public function pendingRemittanceTotal(): int
    {
        return (int) Order::query()
            ->where('payment_method', 'cod')
            ->whereNotNull('cod_collected_at')
            ->whereNull('cod_remitted_at')
            ->get(['cod_collected_dong'])
            ->sum(fn (Order $order): int => (int) $order->cod_collected_dong);
    }

    /**
     * The canonical COD amount for an order, in whole đồng.
     */
    public function expectedAmount(Order $order): int
    {
        return Money::centsToDong(Money::toCents((string) $order->grand_total));
    }
}
