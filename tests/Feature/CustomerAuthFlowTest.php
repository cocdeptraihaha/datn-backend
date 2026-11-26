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
use Illuminate\Support\Facades\Log;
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

    /**
     * Auth guards are cached between requests inside one test; drop them so the
     * bearer token is re-read, matching a real request lifecycle.
     */
    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_otp_login_creates_one_central_account_and_a_tenant_profile(): void
    {
        [, $domain] = $this->makeTenant();

        $payload = $this->loginWithOtp($domain);

        $this->assertArrayNotHasKey('password', $payload['account']);
        $this->assertSame(self::EMAIL, $payload['account']['email']);

        $account = CustomerAccount::where('email', self::EMAIL)->firstOrFail();
        $customer = Customer::where('customer_account_id', $account->id)->firstOrFail();

        $this->withBearer($payload['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('data.account.email', self::EMAIL)
            ->assertJsonPath('data.customer.id', $customer->id);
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

    public function test_customer_orders_are_isolated_per_account(): void
    {
        [, $domain] = $this->makeTenant();
        $token = $this->loginWithOtp($domain)['token'];

        $other = Customer::create(['name' => 'Người Khác', 'email' => 'other@example.test', 'phone' => '0900999999']);
        Order::create([
            'order_number' => 'ORD-OTHER-1',
            'customer_id' => $other->id,
            'customer_name' => 'Người Khác',
            'customer_phone' => '0900999999',
            'grand_total' => 100,
            'shipping_address' => ['address' => '1 Đường A', 'city' => 'HCM'],
        ]);

        $this->withBearer($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withBearer($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders/ORD-OTHER-1'))
            ->assertNotFound();
    }

    public function test_profile_update_syncs_name_to_the_central_account(): void
    {
        [, $domain] = $this->makeTenant();
        $token = $this->loginWithOtp($domain)['token'];
        $account = CustomerAccount::where('email', self::EMAIL)->firstOrFail();

        $this->withBearer($token)
            ->putJson($this->tenantUrl($domain, 'customer/profile'), [
                'name' => 'Tên Mới',
                'gender' => 'female',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Tên Mới');

        $this->assertSame('Tên Mới', $account->fresh()->name);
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
        [, $domain] = $this->makeTenant();

        CustomerEmailOtp::create([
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

    public function test_otp_is_logged_when_the_e2e_flag_is_enabled(): void
    {
        [, $domain] = $this->makeTenant();
        config(['app.customer_otp_log' => true]);
        Log::spy();

        $code = $this->requestOtp($domain);

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'CUSTOMER_OTP'
                && $context['email'] === self::EMAIL
                && $context['code'] === $code);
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
