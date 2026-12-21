<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderServiceRequestDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function __construct(
        public string $orderNumber,
        public string $requestType,
        public string $decision,
        public string $customerName,
        public string $storeName,
        public string $tenantId,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $typeLabel = $this->typeLabel();

        return new Envelope(
            subject: match ($this->decision) {
                self::APPROVED => 'Yêu cầu '.$typeLabel.' cho đơn hàng '.$this->orderNumber.' đã được chấp nhận',
                self::REJECTED => 'Yêu cầu '.$typeLabel.' cho đơn hàng '.$this->orderNumber.' đã bị từ chối',
                default => 'Cập nhật yêu cầu cho đơn hàng '.$this->orderNumber,
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-service-request-decision',
            with: [
                'orderNumber' => $this->orderNumber,
                'requestType' => $this->requestType,
                'typeLabel' => $this->typeLabel(),
                'decision' => $this->decision,
                'customerName' => $this->customerName,
                'storeName' => $this->storeName,
            ],
        );
    }

    private function typeLabel(): string
    {
        return match ($this->requestType) {
            'return' => 'trả hàng',
            'refund' => 'hoàn tiền',
            default => $this->requestType,
        };
    }
}
