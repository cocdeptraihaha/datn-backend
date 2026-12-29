<?php

namespace Tests\Feature;

use App\Mail\CustomerLoginOtpMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerEmailOtp;
use App\Models\Order;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TenantApiTestCase;

class CustomerAuthFlowTest extends TenantApiTestCase
{
    private const EMAIL = 'buyer@example.test';

    private function makeTenant(): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'shop-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        return [$tenant, $domain];
    }

    private function requestOtp(string $domain, string $email = self::EMAIL): string
    {
        Mail::fake();

        $this->postJson($this->tenantUrl($domain, 'customer/otp/request'), [
            'email' => $email,
        ])->assertOk();

        $code = null;

        Mail::assertSent(CustomerLoginOtpMail::class, function (CustomerLoginOtpMail $mail) use ($email, &$code) {
            if (strcasecmp($mail->email, $email) !== 0) {
                return false;
            }

            $code = $mail->code;

            return true;
        });

        $this->assertNotEmpty($code);

        return $code;
    }

    private function loginWithOtp(string $domain, string $email = self::EMAIL): array
    {
        $code = $this->requestOtp($domain, $email);

        return $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => $email,
            'code' => $code,
        ])->assertOk()->json();
    }

    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_same_email_gets_independent_sessions_per_tenant(): void
    {
        [, $domainA] = $this->makeTenant();
        [, $domainB] = $this->makeTenant();

        $tokenA = $this->loginWithOtp($domainA)['token'];
        $tokenB = $this->loginWithOtp($domainB)['token'];

        $this->withBearer($tokenA)
            ->getJson($this->tenantUrl($domainA, 'customer/me'))->assertOk();
        $this->withBearer($tokenA)
            ->getJson($this->tenantUrl($domainB, 'customer/me'))->assertForbidden();
        $this->withBearer($tokenB)
            ->getJson($this->tenantUrl($domainA, 'customer/me'))->assertForbidden();

        $this->withBearer($tokenA)
            ->postJson($this->tenantUrl($domainA, 'customer/logout'))->assertOk();

        $this->withBearer($tokenA)
            ->getJson($this->tenantUrl($domainA, 'customer/me'))->assertUnauthorized();
        $this->withBearer($tokenB)
            ->getJson($this->tenantUrl($domainB, 'customer/me'))->assertOk();
    }

    public function test_same_email_pending_otp_challenges_are_independent_per_shop(): void
    {
        [$tenantA, $domainA] = $this->makeTenant();
        [$tenantB, $domainB] = $this->makeTenant();

        $oldA = $this->requestOtp($domainA);
        $codeB = $this->requestOtp($domainB);
        $otpA = CustomerEmailOtp::where('tenant_id', $tenantA->id)->latest('id')->firstOrFail();
        $otpB = CustomerEmailOtp::where('tenant_id', $tenantB->id)->latest('id')->firstOrFail();
        $this->assertNull($otpA->used_at);
        $this->assertNull($otpB->used_at);
        $this->assertTrue(Hash::check($oldA, $otpA->code_hash));
        $this->assertTrue(Hash::check($codeB, $otpB->code_hash));
        Mail::assertSent(CustomerLoginOtpMail::class, fn (CustomerLoginOtpMail $mail) => filled($mail->storeName));

        $newA = $this->requestOtp($domainA);
        $this->assertNotNull($otpA->fresh()->used_at);
        $this->assertNull($otpB->fresh()->used_at);

        $this->postJson($this->tenantUrl($domainA, 'customer/otp/verify'), [
            'email' => self::EMAIL, 'code' => '000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame(0, $otpB->fresh()->attempts);

        $payloadA = $this->postJson($this->tenantUrl($domainA, 'customer/otp/verify'), [
            'email' => self::EMAIL, 'code' => $newA,
        ])->assertOk()->json();
        $payloadB = $this->postJson($this->tenantUrl($domainB, 'customer/otp/verify'), [
            'email' => self::EMAIL, 'code' => $codeB,
        ])->assertOk()->json();

        $this->assertSame($payloadA['account']['id'], $payloadB['account']['id']);
        $this->assertNotNull($otpB->fresh()->used_at);
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->postJson($this->tenantUrl($domainB, 'customer/otp/verify'), [
            'email' => self::EMAIL, 'code' => $codeB,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_unscoped_legacy_and_other_shop_challenges_are_not_valid_here(): void
    {
        [$tenantA, $domainA] = $this->makeTenant();
        [, $domainB] = $this->makeTenant();
        $legacy = CustomerEmailOtp::create([
            'email' => self::EMAIL, 'code_hash' => Hash::make('555555'), 'expires_at' => now()->addMinutes(5),
        ]);
        $codeA = $this->requestOtp($domainA);
        foreach (['555555', $codeA] as $code) {
            $this->postJson($this->tenantUrl($domainB, 'customer/otp/verify'), [
                'email' => self::EMAIL, 'code' => $code,
            ])->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->assertNull($legacy->fresh()->tenant_id);
        $this->assertNull($legacy->fresh()->used_at);
        $this->assertSame(0, $legacy->fresh()->attempts);
        $otpA = CustomerEmailOtp::where('tenant_id', $tenantA->id)->firstOrFail();
        $this->assertNull($otpA->used_at);
        $this->assertSame(0, $otpA->attempts);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->tenantUrl($domainA, 'customer/otp/verify'), [
                'email' => self::EMAIL, 'code' => '000000',
            ])->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->assertSame(5, $otpA->fresh()->attempts);
        $this->postJson($this->tenantUrl($domainA, 'customer/otp/verify'), [
            'email' => self::EMAIL, 'code' => $codeA,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('customer_accounts', 0);
    }

    public function test_customer_and_merchant_tokens_cannot_cross_apis(): void
    {
        [, $domain] = $this->makeTenant();
        $merchant = User::factory()->create();
        $merchantToken = $merchant->createToken('merchant-test')->plainTextToken;

        $this->withBearer($merchantToken)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertForbidden();

        $customerToken = $this->loginWithOtp($domain)['token'];

        $this->withBearer($customerToken)
            ->getJson('http://'.config('tenancy.root_domain').'/api/admin/dashboard')
            ->assertForbidden();
    }

    public function test_otp_is_single_use_and_wrong_code_is_rejected(): void
    {
        [, $domain] = $this->makeTenant();
        $code = $this->requestOtp($domain);

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => '000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $payload = $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => $code,
        ])->assertOk()->json();

        $this->assertNotEmpty($payload['token']);

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => $code,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_expired_otp_is_rejected(): void
    {
        [$tenant, $domain] = $this->makeTenant();

        CustomerEmailOtp::create([
            'tenant_id' => $tenant->id,
            'email' => self::EMAIL,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_requesting_a_new_code_invalidates_the_old_one(): void
    {
        [, $domain] = $this->makeTenant();
        $oldCode = $this->requestOtp($domain);
        $newCode = $this->requestOtp($domain);

        $this->assertNotSame($oldCode, $newCode);

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => $oldCode,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => $newCode,
        ])->assertOk();
    }

    public function test_verified_email_otp_associates_only_matching_unowned_guest_orders(): void
    {
        [, $domain] = $this->makeTenant();
        $otherAccount = CustomerAccount::create([
            'name' => 'Other', 'email' => 'other@example.test', 'phone' => '0900000001', 'password' => 'password',
        ]);
        $other = Customer::create([
            'customer_account_id' => $otherAccount->id, 'name' => 'Other',
            'email' => 'other@example.test', 'phone' => '0900000001',
        ]);

        $matching = Order::create([
            'order_number' => 'ORD-GUEST-MATCH', 'customer_id' => null, 'customer_name' => 'Buyer',
            'customer_phone' => '0901234567', 'customer_email' => '  Buyer@Example.Test  ',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);
        $owned = Order::create([
            'order_number' => 'ORD-GUEST-OWNED', 'customer_id' => $other->id, 'customer_name' => 'Other',
            'customer_phone' => '0900000001', 'customer_email' => self::EMAIL,
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);
        $phoneOnly = Order::create([
            'order_number' => 'ORD-GUEST-PHONE', 'customer_id' => null, 'customer_name' => 'Other',
            'customer_phone' => '0901234567', 'customer_email' => 'different@example.test',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);

        $code = $this->requestOtp($domain);

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), ['email' => self::EMAIL, 'code' => '000000'])
            ->assertUnprocessable();
        $this->assertNull($matching->fresh()->customer_id);

        $session = $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), ['email' => self::EMAIL, 'code' => $code])
            ->assertOk()->json();

        $this->assertSame($session['customer']['id'], $matching->fresh()->customer_id);
        $this->assertSame($other->id, $owned->fresh()->customer_id);
        $this->assertNull($phoneOnly->fresh()->customer_id);
    }

    public function test_verified_email_otp_associates_guest_customer_orders_without_touching_other_emails_or_registered_accounts(): void
    {
        [, $domain] = $this->makeTenant();
        $guest = Customer::create(['name' => 'Buyer', 'email' => self::EMAIL, 'phone' => '0901234567']);
        $registeredAccount = CustomerAccount::create([
            'name' => 'Registered', 'email' => 'registered@example.test', 'phone' => '0900000002', 'password' => 'password',
        ]);
        $registered = Customer::create([
            'customer_account_id' => $registeredAccount->id, 'name' => 'Registered',
            'email' => 'registered@example.test', 'phone' => '0900000002',
        ]);

        $guestOwnedMatching = Order::create([
            'order_number' => 'ORD-GUEST-OWN-MATCH', 'customer_id' => $guest->id, 'customer_name' => 'Buyer',
            'customer_phone' => '0901234567', 'customer_email' => '  Buyer@Example.Test  ',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);
        $guestOwnedOtherEmail = Order::create([
            'order_number' => 'ORD-GUEST-OWN-OTHER', 'customer_id' => $guest->id, 'customer_name' => 'Buyer',
            'customer_phone' => '0901234567', 'customer_email' => 'other@example.test',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);
        $registeredOrder = Order::create([
            'order_number' => 'ORD-GUEST-REGISTERED', 'customer_id' => $registered->id, 'customer_name' => 'Registered',
            'customer_phone' => '0901234567', 'customer_email' => self::EMAIL,
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]);

        $session = $this->loginWithOtp($domain);

        $this->assertSame($session['customer']['id'], $guestOwnedMatching->fresh()->customer_id);
        $this->assertSame($guest->id, $guestOwnedOtherEmail->fresh()->customer_id);
        $this->assertSame($registered->id, $registeredOrder->fresh()->customer_id);
    }

    public function test_otp_email_is_case_insensitive(): void
    {
        [, $domain] = $this->makeTenant();
        $code = $this->requestOtp($domain, 'Buyer@Example.Test');

        $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => 'buyer@example.test',
            'code' => $code,
        ])->assertOk();

        $this->assertDatabaseHas('customer_accounts', ['email' => 'buyer@example.test']);
    }
}
