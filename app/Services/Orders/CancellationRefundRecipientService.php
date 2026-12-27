<?php

namespace App\Services\Orders;

use App\Exceptions\CheckoutException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use Illuminate\Support\Facades\DB;

class CancellationRefundRecipientService
{
    public function forCustomer(Customer $customer, string $orderNumber): ?array
    {
        $order = $customer->orders()->where('order_number', $orderNumber)->firstOrFail();
        $refund = $this->queryCancellation($order);

        return $refund === null ? null : $this->customerSummary($refund, $order);
    }

    /** @param array{bank_name:string,bank_account_number:string,bank_account_holder:string,confirmed:mixed} $data */
    public function updateForCustomer(Customer $customer, string $orderNumber, array $data): array
    {
        // Resolve ownership inside the transaction. The refund row lock serializes
        // recipient edits against owner approval/confirmation.
        return DB::transaction(function () use ($customer, $orderNumber, $data): array {
            $order = $customer->orders()->where('order_number', $orderNumber)->firstOrFail();
            $refund = OrderRefund::query()->where('order_id', $order->id)
                ->where('cancellation_order_id', $order->id)->lockForUpdate()->firstOrFail();

            if ($order->status !== 'cancelled' || ! $refund->recipient_required || $refund->status !== OrderRefund::PENDING) {
                throw new CheckoutException('refund_recipient_not_editable', 'Không thể thay đổi thông tin nhận hoàn tiền ở trạng thái này.');
            }

            $refund->update([
                'bank_name' => trim($data['bank_name']),
                'bank_account_number' => trim($data['bank_account_number']),
                'bank_account_holder' => trim($data['bank_account_holder']),
                'recipient_submitted_at' => now(),
            ]);

            return $this->customerSummary($refund, $order);
        });
    }

    public function forOwner(int $refundId): ?array
    {
        $refund = OrderRefund::query()->whereNotNull('cancellation_order_id')->findOrFail($refundId);

        // The receiving details are needed only while the manual payment is
        // outstanding. No general list/resource serializes these fields.
        if ($refund->recipient_submitted_at === null
            || ! in_array($refund->status, [OrderRefund::PENDING, OrderRefund::APPROVED], true)) {
            return null;
        }

        return [
            'bank_name' => $refund->bank_name,
            'bank_account_number' => $refund->bank_account_number,
            'bank_account_holder' => $refund->bank_account_holder,
            'submitted_at' => $refund->recipient_submitted_at->toIso8601String(),
        ];
    }

    private function queryCancellation(Order $order): ?OrderRefund
    {
        return OrderRefund::query()->where('order_id', $order->id)
            ->where('cancellation_order_id', $order->id)->first();
    }

    private function customerSummary(OrderRefund $refund, Order $order): array
    {
        $number = $refund->bank_account_number;

        return [
            'id' => (int) $refund->id,
            'amount_dong' => (int) $refund->amount_dong,
            'status' => (string) $refund->status,
            'recipient_submitted' => $refund->recipient_submitted_at !== null,
            'recipient_required' => (bool) $refund->recipient_required,
            'recipient_editable' => $order->status === 'cancelled' && $refund->recipient_required && $refund->status === OrderRefund::PENDING,
            'bank_name' => $refund->bank_name,
            // Even short account numbers must not be revealed in full.
            'bank_account_last4' => is_string($number) && strlen($number) > 4 ? substr($number, -4) : null,
        ];
    }
}
