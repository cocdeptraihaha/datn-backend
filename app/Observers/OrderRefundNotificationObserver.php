<?php

namespace App\Observers;

use App\Mail\OrderRefundMail;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\Orders\RefundRecipientLinkService;
use Illuminate\Support\Facades\Mail;

class OrderRefundNotificationObserver
{
    public function created(OrderRefund $refund): void
    {
        if ($refund->cancellation_order_id === null || ! $refund->recipient_required
            || $refund->status !== OrderRefund::PENDING) {
            return;
        }

        app(RefundRecipientLinkService::class)->issueAndQueue($refund);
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
