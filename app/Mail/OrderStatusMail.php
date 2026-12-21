<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderStatusMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public const CONFIRMED = 'confirmed';

    public const DISPATCHED = 'dispatched';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    public function __construct(
        public string $orderNumber,
        public string $event,
        public string $customerName,
        public string $storeName,
        public string $tenantId,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: match ($this->event) {
                self::CONFIRMED => 'Đơn hàng '.$this->orderNumber.' đã được xác nhận',
                self::DISPATCHED => 'Đơn hàng '.$this->orderNumber.' đang được giao',
                self::DELIVERED => 'Đơn hàng '.$this->orderNumber.' đã được giao',
                self::CANCELLED => 'Đơn hàng '.$this->orderNumber.' đã bị hủy',
                default => 'Cập nhật đơn hàng '.$this->orderNumber,
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-status',
            with: [
                'event' => $this->event,
                'orderNumber' => $this->orderNumber,
                'customerName' => $this->customerName,
                'storeName' => $this->storeName,
            ],
        );
    }
}
