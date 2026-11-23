<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TenantApiTestCase;

class CustomerAuthFlowTest extends TenantApiTestCase
{
    private const CREDENTIALS = [
        'name' => 'Khách Hàng',
        'email' => 'buyer@example.test',
        'phone' => '0900123456',
        'password' => 'secret-pass',
        'password_confirmation' => 'secret-pass',
    ];

    private function makeTenant(): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'shop-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        return [$tenant, $domain];
    }

    private function registerOn(string $domain): array
    {
        return $this->postJson($this->tenantUrl($domain, 'customer/register'), self::CREDENTIALS)
            ->assertCreated()
            ->json();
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

    public function test_register_creates_one_central_account_and_a_tenant_profile(): void
    {
        [, $domain] = $this->makeTenant();

        $payload = $this->registerOn($domain);

        $this->assertArrayNotHasKey('password', $payload['account']);

        $account = CustomerAccount::where('email', self::CREDENTIALS['email'])->firstOrFail();
        $customer = Customer::where('customer_account_id', $account->id)->firstOrFail();
        $this->assertSame('Khách Hàng', $customer->name);

        $this->withBearer($payload['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('account.email', self::CREDENTIALS['email'])
            ->assertJsonPath('customer.id', $customer->id);
    }

    public function test_same_account_gets_independent_sessions_per_tenant(): void
    {
        [, $domainA] = $this->makeTenant();
        [, $domainB] = $this->makeTenant();

        $tokenA = $this->registerOn($domainA)['token'];
        $tokenB = $this->postJson($this->tenantUrl($domainB, 'customer/login'), [
            'email' => self::CREDENTIALS['email'],
            'password' => self::CREDENTIALS['password'],
        ])->assertOk()->json('token');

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

        $customerToken = $this->registerOn($domain)['token'];

        $this->withBearer($customerToken)
            ->getJson('http://'.config('tenancy.root_domain').'/api/admin/dashboard')
            ->assertForbidden();
    }

    public function test_customer_orders_are_isolated_per_account(): void
    {
        [, $domain] = $this->makeTenant();
        $token = $this->registerOn($domain)['token'];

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

    public function test_profile_update_and_password_change_use_the_central_account(): void
    {
        [, $domain] = $this->makeTenant();
        $token = $this->registerOn($domain)['token'];
        $account = CustomerAccount::where('email', self::CREDENTIALS['email'])->firstOrFail();

        $this->withBearer($token)
            ->putJson($this->tenantUrl($domain, 'customer/profile'), [
                'name' => 'Tên Mới',
                'gender' => 'female',
            ])
            ->assertOk()
            ->assertJsonPath('name', 'Tên Mới');

        $this->assertSame('Tên Mới', $account->fresh()->name);

        $this->withBearer($token)
            ->putJson($this->tenantUrl($domain, 'customer/password'), [
                'current_password' => self::CREDENTIALS['password'],
                'password' => 'new-secret-pass',
                'password_confirmation' => 'new-secret-pass',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('new-secret-pass', $account->fresh()->password));

        $this->postJson($this->tenantUrl($domain, 'customer/login'), [
            'email' => self::CREDENTIALS['email'],
            'password' => self::CREDENTIALS['password'],
        ])->assertUnprocessable();

        $this->postJson($this->tenantUrl($domain, 'customer/login'), [
            'email' => self::CREDENTIALS['email'],
            'password' => 'new-secret-pass',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_duplicate_email_cannot_register_twice(): void
    {
        [, $domain] = $this->makeTenant();
        $this->registerOn($domain);

        $this->postJson($this->tenantUrl($domain, 'customer/register'), self::CREDENTIALS)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }
}
