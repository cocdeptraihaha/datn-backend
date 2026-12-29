<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderRefundMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const STAGE_REQUEST_BANK_INFO = 'request_bank_info';

    public const STAGE_DECISION = 'decision';

    public const STAGE_COMPLETED = 'completed';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function __construct(
        public string $orderNumber,
        public string $stage,
        public ?string $decision,
        public int $amountDong,
        public string $customerName,
        public string $storeName,
        public string $tenantId,
        public ?string $rejectionReason = null,
        public ?string $orderUrl = null,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: match ($this->stage) {
                self::STAGE_REQUEST_BANK_INFO => 'Bổ sung thông tin nhận hoàn tiền cho đơn hàng '.$this->orderNumber,
                self::STAGE_COMPLETED => 'Đã hoàn tiền cho đơn hàng '.$this->orderNumber,
                self::STAGE_DECISION => $this->decision === self::REJECTED
                    ? 'Yêu cầu hoàn tiền cho đơn hàng '.$this->orderNumber.' đã bị từ chối'
                    : 'Yêu cầu hoàn tiền cho đơn hàng '.$this->orderNumber.' đã được duyệt',
                default => 'Cập nhật hoàn tiền cho đơn hàng '.$this->orderNumber,
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-refund',
            with: [
                'orderNumber' => $this->orderNumber,
                'stage' => $this->stage,
                'decision' => $this->decision,
                'amountDong' => $this->amountDong,
                'customerName' => $this->customerName,
                'storeName' => $this->storeName,
                'rejectionReason' => $this->rejectionReason,
                'orderUrl' => $this->orderUrl,
            ],
        );
    }
}
