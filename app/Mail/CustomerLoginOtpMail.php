<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerLoginOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $email,
        public string $code,
        public int $expiresInMinutes = 10,
        public ?string $storeName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Mã đăng nhập khách hàng',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.customer-login-otp',
            with: [
                'email' => $this->email,
                'code' => $this->code,
                'expiresInMinutes' => $this->expiresInMinutes,
                'storeName' => $this->storeName,
            ],
        );
    }
}
