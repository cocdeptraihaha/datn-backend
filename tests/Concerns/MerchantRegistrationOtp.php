<?php

namespace Tests\Concerns;

use App\Mail\MerchantRegistrationOtpMail;
use Illuminate\Support\Facades\Mail;

trait MerchantRegistrationOtp
{
    protected function requestMerchantRegistrationOtp(string $email, array $overrides = []): string
    {
        $payload = array_merge([
            'name' => 'Chủ shop',
            'email' => $email,
            'password' => 'secret-pass-123',
            'password_confirmation' => 'secret-pass-123',
        ], $overrides);

        $this->postJson('http://localhost/api/auth/register/otp', $payload)->assertOk();

        $mailable = Mail::sent(
            MerchantRegistrationOtpMail::class,
            fn (MerchantRegistrationOtpMail $mail) => strcasecmp($mail->email, $email) === 0,
        )->last();

        $this->assertNotNull($mailable, 'No registration OTP mail was sent for '.$email);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $mailable->code);

        return $mailable->code;
    }
}
