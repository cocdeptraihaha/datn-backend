<?php

namespace App\Observers;

use App\Mail\OrderRefundMail;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Support\CancellationRefundContact;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class OrderRefundNotificationObserver
{
    public function created(OrderRefund $refund): void
    {
        if ($refund->cancellation_order_id === null || ! $refund->recipient_required
            || $refund->status !== OrderRefund::PENDING) {
            return;
        }

        $order = Order::query()->find($refund->order_id);
        $tenantId = (string) (tenant('id') ?? '');
        if ($order === null || $tenantId === '') {
            return;
        }
        $contact = CancellationRefundContact::forOrder($order);
        if ($contact === null) {
            return;
        }

        $mail = new OrderRefundMail(
            orderNumber: (string) $order->order_number,
            stage: OrderRefundMail::STAGE_REQUEST_BANK_INFO,
            decision: null,
            amountDong: (int) $refund->amount_dong,
            customerName: (string) $order->customer_name,
            storeName: (string) (tenant('store_name') ?? $tenantId),
            tenantId: $tenantId,
            orderUrl: $contact['url'],
        );

        // The refund row is unique per cancellation and is created only once.
        // Never queue a request if the cancellation transaction rolls back.
        $refundId = (int) $refund->id;
        $refund->getConnection()->afterCommit(function () use ($contact, $mail, $tenantId, $refundId): void {
            try {
                Mail::to($contact['email'])->queue($mail);
            } catch (\Throwable) {
                // A transport/queue failure is not a cancellation failure. The
                // buyer can still enter the details in their authenticated account.
                // Avoid logging email addresses, payloads or transport credentials.
                Log::warning('Cancellation refund recipient mail could not be queued.', [
                    'tenant_id' => $tenantId,
                    'refund_id' => $refundId,
                ]);
            }
        });
    }

    public function updated(OrderRefund $refund): void
    {
        if (! $refund->wasChanged('status')) {
            return;
        }

        $status = (string) $refund->status;
        $previous = (string) $refund->getOriginal('status');

        $stage = null;
        $decision = null;

        if ($status === OrderRefund::APPROVED && $previous === OrderRefund::PENDING) {
            $stage = OrderRefundMail::STAGE_DECISION;
            $decision = OrderRefundMail::APPROVED;
        } elseif ($status === OrderRefund::REJECTED
            && in_array($previous, [OrderRefund::PENDING, OrderRefund::APPROVED], true)) {
            $stage = OrderRefundMail::STAGE_DECISION;
            $decision = OrderRefundMail::REJECTED;
        } elseif ($status === OrderRefund::CONFIRMED && $previous === OrderRefund::APPROVED) {
            $stage = OrderRefundMail::STAGE_COMPLETED;
        }

        if ($stage === null) {
            return;
        }

        $tenantId = (string) (tenant('id') ?? '');

        if ($tenantId === '') {
            return;
        }

        $order = Order::query()->find($refund->order_id);

        if ($order === null) {
            return;
        }

        $email = trim((string) $order->customer_email);

        if ($email === '') {
            return;
        }

        $storeName = (string) (tenant('store_name') ?? $tenantId);

        Mail::to($email)->queue(new OrderRefundMail(
            orderNumber: (string) $order->order_number,
            stage: $stage,
            decision: $decision,
            amountDong: (int) $refund->amount_dong,
            customerName: (string) $order->customer_name,
            storeName: $storeName,
            tenantId: $tenantId,
            rejectionReason: $decision === OrderRefundMail::REJECTED
                ? (string) ($refund->rejection_reason ?? '')
                : null,
        ));
    }
}
