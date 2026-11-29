<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StaffInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $groupLabels  nhãn tiếng Việt của các nhóm quyền
     */
    public function __construct(
        public string $token,
        public string $email,
        public string $storeName,
        public array $groupLabels = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Lời mời tham gia cửa hàng '.$this->storeName,
        );
    }

    public function content(): Content
    {
        $url = rtrim((string) config('app.frontend_url'), '/').'/auth/accept-invitation?'.http_build_query([
            'token' => $this->token,
            'email' => $this->email,
        ]);

        return new Content(
            view: 'mail.staff-invitation',
            with: [
                'url' => $url,
                'email' => $this->email,
                'storeName' => $this->storeName,
                'groupLabels' => $this->groupLabels,
            ],
        );
    }
}
