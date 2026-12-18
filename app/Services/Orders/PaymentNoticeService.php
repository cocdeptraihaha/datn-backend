<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\PaymentNotice;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Durable in-app payment notices for both sides of an order.
 *
 * A notice is written once per order, event and recipient. Replayed callbacks,
 * COD remittance retries or refund confirmations therefore never duplicate it.
 */
class PaymentNoticeService
{
    private const EVENTS = [
        PaymentNotice::EVENT_PAID,
        PaymentNotice::EVENT_REFUNDED,
    ];

    public function notify(Order $order, string $event, string $reference): void
    {
        if (! in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException("Unsupported payment notice event [{$event}].");
        }

        $orderNumber = (string) $order->order_number;
        $amount = $this->amount($order, $event, $reference);
        $now = now();

        /** @var array<int, array{recipient_type: string, customer_id: int|null}> $recipients */
        $recipients = [[
            'recipient_type' => PaymentNotice::RECIPIENT_SHOP,
            'customer_id' => null,
        ]];

        if ($order->customer_id !== null) {
            $recipients[] = [
                'recipient_type' => PaymentNotice::RECIPIENT_CUSTOMER,
                'customer_id' => (int) $order->customer_id,
            ];
        }

        $notices = [];

        foreach ($recipients as $recipient) {
            $dedupeKey = $event === PaymentNotice::EVENT_PAID
                ? "paid:{$order->id}:{$recipient['recipient_type']}"
                : "refunded:{$order->id}:{$reference}:{$recipient['recipient_type']}";

            $notices[] = [
                'order_id' => $order->id,
                'order_number' => $orderNumber,
                'customer_id' => $recipient['customer_id'],
                'recipient_type' => $recipient['recipient_type'],
                'event' => $event,
                'reference' => $reference,
                'amount_dong' => $amount,
                'title' => $event === PaymentNotice::EVENT_PAID
                    ? 'Đơn '.$orderNumber.' đã được thanh toán'
                    : 'Đơn '.$orderNumber.' đã hoàn tiền',
                'message' => $event === PaymentNotice::EVENT_PAID
                    ? ($recipient['recipient_type'] === PaymentNotice::RECIPIENT_SHOP
                        ? 'Cửa hàng đã nhận thanh toán cho đơn '.$orderNumber.'.'
                        : 'Thanh toán cho đơn '.$orderNumber.' đã được xác nhận.')
                    : ($recipient['recipient_type'] === PaymentNotice::RECIPIENT_SHOP
                        ? 'Cửa hàng đã xác nhận hoàn tiền cho đơn '.$orderNumber.'.'
                        : 'Đơn '.$orderNumber.' đã được hoàn tiền.'),
                'dedupe_key' => $dedupeKey,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('payment_notices')->insertOrIgnore($notices);
    }

    private function amount(Order $order, string $event, string $reference): int
    {
        if ($event === PaymentNotice::EVENT_PAID
            && $order->payment_method === 'cod'
            && $order->cod_remitted_dong !== null) {
            return (int) $order->cod_remitted_dong;
        }

        if ($event === PaymentNotice::EVENT_REFUNDED) {
            return $this->confirmedRefundAmount($order, $reference);
        }

        return $order->grandTotalDong();
    }

    private function confirmedRefundAmount(Order $order, string $reference): int
    {
        if (! ctype_digit($reference)) {
            throw new InvalidArgumentException('Refund notice reference must be the confirmed refund ID.');
        }

        $refund = DB::table('order_refunds')
            ->where('id', (int) $reference)
            ->where('order_id', $order->id)
            ->where('status', 'confirmed')
            ->first(['amount_dong']);

        if ($refund === null) {
            throw new InvalidArgumentException('Confirmed refund not found for this order.');
        }

        return (int) $refund->amount_dong;
    }
}
