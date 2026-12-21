<?php

namespace App\Observers;

use App\Mail\OrderServiceRequestDecisionMail;
use App\Models\Order;
use App\Models\OrderServiceRequest;
use Illuminate\Support\Facades\Mail;

class OrderServiceRequestNotificationObserver
{
    public function updated(OrderServiceRequest $serviceRequest): void
    {
        if (! $serviceRequest->wasChanged('status')) {
            return;
        }

        $status = (string) $serviceRequest->status;

        if (! in_array($status, [OrderServiceRequestDecisionMail::APPROVED, OrderServiceRequestDecisionMail::REJECTED], true)) {
            return;
        }

        $tenantId = (string) (tenant('id') ?? '');

        if ($tenantId === '') {
            return;
        }

        $order = Order::query()->find($serviceRequest->order_id);

        if ($order === null) {
            return;
        }

        $email = trim((string) $order->customer_email);

        if ($email === '') {
            return;
        }

        $storeName = (string) (tenant('store_name') ?? $tenantId);

        Mail::to($email)->queue(new OrderServiceRequestDecisionMail(
            orderNumber: (string) $order->order_number,
            requestType: (string) $serviceRequest->type,
            decision: $status,
            customerName: (string) $order->customer_name,
            storeName: $storeName,
            tenantId: $tenantId,
        ));
    }
}
