<?php

namespace Tests\Feature;

use App\Mail\CustomerLoginOtpMail;
use App\Models\CustomerAccount;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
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

    public function test_merchant_tokens_are_independent_and_expire_absolutely_after_eight_hours_without_sliding(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $user = User::factory()->create(['email' => 'owner@example.test', 'password' => 'password']);

        $login = fn () => $this->postJson('http://localhost/api/auth/login', [
            'email' => 'owner@example.test',
            'password' => 'password',
        ])->assertOk();

        $first = $login();
        $this->travelTo(Carbon::parse('2026-12-20 11:00:00', 'UTC'));
        $second = $login();
        $third = $login();

        $this->assertSame('2026-12-20T18:00:00+00:00', $first->json('meta.expires_at'));
        $this->assertSame('2026-12-20T19:00:00+00:00', $second->json('meta.expires_at'));
        $this->assertSame('2026-12-20T19:00:00+00:00', $third->json('meta.expires_at'));

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->orderBy('id')
            ->get();

        $this->assertSame([
            '2026-12-20T18:00:00+00:00',
            '2026-12-20T19:00:00+00:00',
            '2026-12-20T19:00:00+00:00',
        ], $tokens->map(fn (PersonalAccessToken $token) => $token->expires_at?->toIso8601String())->all());

        $tokenOne = $first->json('meta.token');
        $tokenTwo = $second->json('meta.token');
        $tokenThree = $third->json('meta.token');

        $this->withBearer($tokenThree)
            ->postJson('http://localhost/api/auth/logout')
            ->assertOk();
        $this->withBearer($tokenThree)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
        $this->withBearer($tokenOne)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk();
        $this->withBearer($tokenTwo)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk();

        $this->travelTo(Carbon::parse('2026-12-20 17:59:59', 'UTC'));
        $this->withBearer($tokenOne)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T18:00:00+00:00');

        $this->assertSame(
            '2026-12-20T18:00:00+00:00',
            PersonalAccessToken::query()->where('tokenable_id', $user->id)->orderBy('id')->firstOrFail()->expires_at?->toIso8601String(),
        );

        $this->travelTo(Carbon::parse('2026-12-20 18:00:00', 'UTC'));
        $this->withBearer($tokenOne)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
        $this->withBearer($tokenTwo)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T19:00:00+00:00');

        $this->travelTo(Carbon::parse('2026-12-20 18:59:59', 'UTC'));
        $this->withBearer($tokenTwo)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk();

        $this->travelTo(Carbon::parse('2026-12-20 19:00:00', 'UTC'));
        $this->withBearer($tokenTwo)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_merchant_legacy_tokens_use_created_at_and_keep_an_earlier_expiry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $user = User::factory()->create();

        $legacyValid = $this->legacyToken($user, 'legacy-valid', now()->subHours(4));
        $legacyExpired = $this->legacyToken($user, 'legacy-expired', now()->subHours(9));
        $earlier = $user->createToken('earlier', ['*'], now()->addHour())->plainTextToken;

        $this->withBearer($legacyValid)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T14:00:00+00:00');
        $this->withBearer($legacyExpired)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
        $this->withBearer($earlier)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T11:00:00+00:00');

        $this->travelTo(Carbon::parse('2026-12-20 11:00:01', 'UTC'));
        $this->withBearer($earlier)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
        $this->withBearer($legacyValid)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk();

        $this->travelTo(Carbon::parse('2026-12-20 14:00:01', 'UTC'));
        $this->withBearer($legacyValid)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_merchant_stored_expiry_later_than_eight_hours_is_capped(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $user = User::factory()->create();
        $capped = $user->createToken('capped', ['*'], now()->addHours(20))->plainTextToken;

        $this->withBearer($capped)
            ->getJson('http://localhost/api/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T18:00:00+00:00');

        $this->travelTo(Carbon::parse('2026-12-20 18:00:01', 'UTC'));
        $this->withBearer($capped)
            ->getJson('http://localhost/api/auth/me')
            ->assertUnauthorized();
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

    public function test_customer_logout_and_logout_all_only_revoke_the_intended_devices(): void
    {
        [, $domain] = $this->makeTenant();
        $sessionOne = $this->loginCustomer($domain);
        $sessionTwo = $this->loginCustomer($domain);

        $this->withBearer($sessionOne['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk();
        $this->withBearer($sessionTwo['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk();

        $this->withBearer($sessionOne['token'])
            ->postJson($this->tenantUrl($domain, 'customer/logout'))
            ->assertOk();
        $this->withBearer($sessionOne['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();
        $this->withBearer($sessionTwo['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk();

        $this->withBearer($sessionTwo['token'])
            ->postJson($this->tenantUrl($domain, 'customer/logout-all'))
            ->assertOk();
        $this->withBearer($sessionTwo['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();

        $account = CustomerAccount::where('email', 'buyer@example.test')->firstOrFail();
        $this->assertSame(0, $account->tokens()->count());
    }

    public function test_customer_legacy_tokens_use_created_at_and_preserve_earlier_or_capped_expiry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        [$tenant, $domain] = $this->makeTenant();
        $this->loginCustomer($domain);
        $account = CustomerAccount::where('email', 'buyer@example.test')->firstOrFail();
        $abilities = ['customer', 'tenant:'.$tenant->id];

        $legacyValid = $this->legacyToken($account, 'legacy-valid', now()->subHours(23), $abilities);
        $legacyExpired = $this->legacyToken($account, 'legacy-expired', now()->subHours(25), $abilities);
        $earlier = $account->createToken('earlier', $abilities, now()->addHours(2))->plainTextToken;
        $capped = $account->createToken('capped', $abilities, now()->addHours(30))->plainTextToken;

        $this->withBearer($legacyValid)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T11:00:00+00:00');
        $this->withBearer($legacyExpired)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();
        $this->withBearer($earlier)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-20T12:00:00+00:00');
        $this->withBearer($capped)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('meta.expires_at', '2026-12-21T10:00:00+00:00');

        $this->travelTo(Carbon::parse('2026-12-20 12:00:01', 'UTC'));
        $this->withBearer($earlier)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();

        $this->travelTo(Carbon::parse('2026-12-21 10:00:01', 'UTC'));
        $this->withBearer($legacyValid)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertUnauthorized();
        $this->withBearer($capped)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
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

    private function legacyToken(
        User|CustomerAccount $tokenable,
        string $name,
        Carbon $createdAt,
        array $abilities = ['*'],
    ): string {
        $token = $tokenable->createToken($name, $abilities);
        $token->accessToken->forceFill([
            'created_at' => $createdAt,
            'expires_at' => null,
        ])->save();

        return $token->plainTextToken;
    }
}
