<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $token,
        public string $email,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Đặt lại mật khẩu quản trị - '.config('app.name'),
        );
    }

    public function content(): Content
    {
        $url = rtrim((string) config('app.frontend_url'), '/').'/auth/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $this->email,
        ]);

        return new Content(
            view: 'mail.reset-password',
            with: ['url' => $url, 'email' => $this->email],
        );
    }
}
