<?php

namespace Tests\Feature;

use App\Mail\CustomerResetPasswordMail;
use App\Mail\ResetPasswordMail;
use App\Models\CustomerAccount;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TenantApiTestCase;

class MailPasswordResetTest extends TenantApiTestCase
{
    private function makeTenant(): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'mail-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        return [$tenant, $domain];
    }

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

    public function test_customer_forgot_password_uses_storefront_link_and_reset_revokes_sessions(): void
    {
        [, $domain] = $this->makeTenant();
        Mail::fake();

        $register = $this->postJson($this->tenantUrl($domain, 'customer/register'), [
            'name' => 'Mail Customer',
            'email' => 'mail-customer@example.test',
            'password' => 'secret-pass',
            'password_confirmation' => 'secret-pass',
        ])->assertCreated()->json();

        $this->postJson($this->tenantUrl($domain, 'customer/password/forgot'), [
            'email' => 'mail-customer@example.test',
        ])->assertOk();

        Mail::assertQueued(CustomerResetPasswordMail::class, function (CustomerResetPasswordMail $mail) use ($domain) {
            return $mail->email === 'mail-customer@example.test'
                && str_contains($mail->url, $domain)
                && str_contains($mail->url, '/account/reset-password');
        });

        $account = CustomerAccount::where('email', 'mail-customer@example.test')->firstOrFail();
        $token = Password::broker('customer_accounts')->createToken($account);

        $this->postJson($this->tenantUrl($domain, 'customer/password/reset'), [
            'token' => $token,
            'email' => 'mail-customer@example.test',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-pass', $account->fresh()->password));

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$register['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();

        $this->postJson($this->tenantUrl($domain, 'customer/login'), [
            'email' => 'mail-customer@example.test',
            'password' => 'new-secret-pass',
        ])->assertOk()->assertJsonStructure(['token']);
    }
}
