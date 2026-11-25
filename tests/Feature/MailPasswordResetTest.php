<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TenantApiTestCase;

class MailPasswordResetTest extends TenantApiTestCase
{
    public function test_merchant_forgot_password_queues_reset_mail_and_reset_works(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $user->createToken('old-session');

        $this->postJson($this->adminUrl('auth/password/forgot'), [
            'email' => 'owner@example.test',
        ])->assertOk();

        Mail::assertQueued(ResetPasswordMail::class, function (ResetPasswordMail $mail) {
            return $mail->email === 'owner@example.test' && $mail->token !== '';
        });

        $token = Password::broker()->createToken($user);

        $this->postJson($this->adminUrl('auth/password/reset'), [
            'token' => $token,
            'email' => 'owner@example.test',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-pass', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_merchant_reset_rejects_invalid_token(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'owner@example.test']);

        $this->postJson($this->adminUrl('auth/password/reset'), [
            'token' => 'invalid-token',
            'email' => 'owner@example.test',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }
}
