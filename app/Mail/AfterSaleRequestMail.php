<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AfterSaleRequestMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $requestNumber,
        public string $orderNumber,
        public string $event,
        public string $recipientType,
        public string $requestType,
        public string $status,
        public int $amountDong,
        public string $customerName,
        public string $storeName,
        public string $tenantId,
        public ?string $note = null,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $label = trim($this->requestNumber) !== '' ? $this->requestNumber : $this->orderNumber;

        return new Envelope(
            subject: match ($this->event) {
                'created' => 'Đã tiếp nhận yêu cầu '.$label,
                'approved' => 'Yêu cầu '.$label.' đã được chấp nhận',
                'rejected' => 'Yêu cầu '.$label.' đã bị từ chối',
                'cancelled' => 'Khách đã hủy yêu cầu '.$label,
                'bank_account_updated' => 'Khách đã cập nhật tài khoản nhận tiền cho '.$label,
                'return_shipment_updated' => 'Khách đã cập nhật vận đơn trả hàng cho '.$label,
                'goods_received' => 'Cửa hàng đã nhận hàng trả cho '.$label,
                'waiting_refund' => 'Yêu cầu '.$label.' đang chờ hoàn tiền',
                'replacement_shipped' => 'Đã gửi hàng thay thế cho '.$label,
                'refund_confirmed' => 'Đã hoàn tiền cho yêu cầu '.$label,
                'completed' => 'Yêu cầu '.$label.' đã hoàn tất',
                'conversion_proposed' => 'Cửa hàng đề nghị chuyển hình thức xử lý cho '.$label,
                'conversion_rejected' => 'Khách không đồng ý chuyển hình thức cho '.$label,
                default => 'Cập nhật yêu cầu '.$label,
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.after-sale-request',
            with: [
                'requestNumber' => $this->requestNumber,
                'orderNumber' => $this->orderNumber,
                'event' => $this->event,
                'recipientType' => $this->recipientType,
                'requestType' => $this->requestType,
                'status' => $this->status,
                'amountDong' => $this->amountDong,
                'customerName' => $this->customerName,
                'storeName' => $this->storeName,
                'note' => $this->note,
            ],
        );
    }
}
