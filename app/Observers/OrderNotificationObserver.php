<?php

namespace App\Observers;

use App\Mail\OrderStatusMail;
use App\Models\Order;
use Illuminate\Support\Facades\Mail;

class OrderNotificationObserver
{
    public function updated(Order $order): void
    {
        $events = [];

        if ($order->wasChanged('status')) {
            $status = (string) $order->status;

            if ($status === 'confirmed') {
                $events[] = OrderStatusMail::CONFIRMED;
            } elseif ($status === 'cancelled' && (string) $order->fulfillment_status !== 'returned') {
                $events[] = OrderStatusMail::CANCELLED;
            }
        }

        if ($order->wasChanged('fulfillment_status')) {
            $fulfillment = (string) $order->fulfillment_status;

            if ($fulfillment === 'fulfilled') {
                $events[] = OrderStatusMail::DISPATCHED;
            } elseif ($fulfillment === 'delivered') {
                $events[] = OrderStatusMail::DELIVERED;
            }
        }

        if ($events === []) {
            return;
        }

        $email = trim((string) $order->customer_email);
        $tenantId = (string) (tenant('id') ?? '');

        if ($email === '' || $tenantId === '') {
            return;
        }

        $storeName = (string) (tenant('store_name') ?? $tenantId);

        foreach ($events as $event) {
            Mail::to($email)->queue(new OrderStatusMail(
                orderNumber: (string) $order->order_number,
                event: $event,
                customerName: (string) $order->customer_name,
                storeName: $storeName,
                tenantId: $tenantId,
            ));
        }
    }
}
