<?php

namespace Tests\Feature;

use App\Mail\CustomerLoginOtpMail;
use App\Models\CustomerAccount;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use Database\Factories\TenantFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TenantApiTestCase;

class TokenExpiryTest extends TenantApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_customer_tokens_expire_absolutely_after_twenty_four_hours_and_keep_separate_shop_abilities(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        [$tenantA, $domainA] = $this->makeTenant();
        [$tenantB, $domainB] = $this->makeTenant();

        $sessionA = $this->loginCustomer($domainA);
        $sessionB = $this->loginCustomer($domainB);
        $this->travelTo(Carbon::parse('2026-12-20 11:00:00', 'UTC'));
        $laterSessionA = $this->loginCustomer($domainA);

        $this->assertSame('2026-12-21T10:00:00+00:00', $sessionA['expires_at']);
        $this->assertSame('2026-12-21T10:00:00+00:00', $sessionB['expires_at']);
        $this->assertSame('2026-12-21T11:00:00+00:00', $laterSessionA['expires_at']);
        $this->assertArrayNotHasKey('data', $sessionA);

        $account = CustomerAccount::where('email', 'buyer@example.test')->firstOrFail();
        $tokensA = $account->tokens()
            ->where('name', 'customer-session:'.$tenantA->id)
            ->orderBy('id')
            ->get();
        $tokenB = $account->tokens()->where('name', 'customer-session:'.$tenantB->id)->firstOrFail();

        $this->assertSame([
            '2026-12-21T10:00:00+00:00',
            '2026-12-21T11:00:00+00:00',
        ], $tokensA->map(fn (PersonalAccessToken $token) => $token->expires_at?->toIso8601String())->all());
        $this->assertSame('2026-12-21T10:00:00+00:00', $tokenB->expires_at?->toIso8601String());
        foreach ($tokensA as $token) {
            $this->assertSame(['customer', 'tenant:'.$tenantA->id], $token->abilities);
        }
        $this->assertSame(['customer', 'tenant:'.$tenantB->id], $tokenB->abilities);

        $this->travelTo(Carbon::parse('2026-12-21 09:59:59', 'UTC'));
        $this->withBearer($sessionA['token'])
            ->getJson($this->tenantUrl($domainA, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-21T10:00:00+00:00');
        $this->withBearer($sessionA['token'])
            ->getJson($this->tenantUrl($domainB, 'customer/me'))
            ->assertForbidden();

        $this->travelTo(Carbon::parse('2026-12-21 10:00:00', 'UTC'));
        $this->withBearer($sessionA['token'])
            ->getJson($this->tenantUrl($domainA, 'customer/me'))
            ->assertUnauthorized();
        $this->withBearer($sessionB['token'])
            ->getJson($this->tenantUrl($domainB, 'customer/me'))
            ->assertUnauthorized();
        $this->withBearer($laterSessionA['token'])
            ->getJson($this->tenantUrl($domainA, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-21T11:00:00+00:00');

        $this->travelTo(Carbon::parse('2026-12-21 10:59:59', 'UTC'));
        $this->withBearer($laterSessionA['token'])
            ->getJson($this->tenantUrl($domainA, 'customer/me'))
            ->assertOk();

        $this->travelTo(Carbon::parse('2026-12-21 11:00:00', 'UTC'));
        $this->withBearer($laterSessionA['token'])
            ->getJson($this->tenantUrl($domainA, 'customer/me'))
            ->assertUnauthorized();
    }

    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * @return array{0: Tenant, 1: string}
     */
    private function makeTenant(): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'shop-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        return [$tenant, $domain];
    }

    /**
     * @return array<string, mixed>
     */
    private function loginCustomer(string $domain): array
    {
        Mail::fake();

        $this->postJson($this->tenantUrl($domain, 'customer/otp/request'), [
            'email' => 'buyer@example.test',
        ])->assertOk();

        $code = null;
        Mail::assertSent(CustomerLoginOtpMail::class, function (CustomerLoginOtpMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => 'buyer@example.test',
            'code' => $code,
        ])->assertOk()->json();
    }
}
