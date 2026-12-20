<?php

namespace Tests\Feature\Contract;

use App\Mail\CustomerLoginOtpMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class CustomerAccountContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const CUSTOMER_KEYS = [
        'id', 'customer_account_id', 'name', 'email', 'phone', 'gender',
        'default_address', 'loyalty_points', 'created_at', 'updated_at',
    ];

    private const EMAIL = 'khach-contract@example.test';

    public function test_otp_verify_stays_flat_but_me_is_wrapped(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $this->assertArrayHasKey('token', $session);
        $this->assertArrayHasKey('expires_at', $session);
        $this->assertArrayHasKey('account', $session);
        $this->assertArrayHasKey('customer', $session);
        $this->assertArrayNotHasKey('data', $session);
        $this->assertArrayNotHasKey('password', $session['account']);
        $this->assertSame(self::EMAIL, $session['account']['email']);

        $account = CustomerAccount::where('email', self::EMAIL)->firstOrFail();
        $customer = Customer::where('customer_account_id', $account->id)->firstOrFail();
        $this->assertSame($session['customer']['id'], $customer->id);

        $me = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk();

        $this->assertEnvelope($me, ['expires_at']);
        $this->assertSame($session['expires_at'], $me->json('meta.expires_at'));
        $this->assertSame(
            ['account', 'customer'],
            array_keys($me->json('data')),
        );
        $me->assertJsonPath('data.account.email', self::EMAIL);
        $me->assertJsonPath('data.customer.id', $session['customer']['id']);
    }

    public function test_addresses_wraps_the_address_object_in_data(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/addresses'))
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->putJson($this->tenantUrl($domain, 'customer/addresses'), [
            'address' => [
                'street' => '12 Lý Thái Tổ',
                'city' => 'Hà Nội',
                'ward' => 'Tràng Tiền',
                'province_code' => 1,
                'ward_code' => 2,
            ],
        ])->assertOk()
            ->assertJsonPath('data.street', '12 Lý Thái Tổ')
            ->assertJsonPath('data.province_code', 1);
    }

    public function test_addresses_keep_the_original_validation_rules(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['address' => ['city' => 'Hà Nội']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address.street', 'address.ward']);
    }

    public function test_profile_update_returns_the_customer_in_data(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $response = $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/profile'), [
                'name' => 'Tên Mới',
                'gender' => 'female',
            ])->assertOk();

        $this->assertEnvelope($response);
        $response->assertJsonPath('data.name', 'Tên Mới');
        $response->assertJsonPath('data.gender', 'female');
        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertSame('Tên Mới', CustomerAccount::where('email', self::EMAIL)->firstOrFail()->name);
    }

    public function test_customer_orders_are_paginated(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $customerId = $session['customer']['id'];
        $this->makeOrder($customerId, 'ORD-CUS-1');

        $response = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.order_number', 'ORD-CUS-1');
    }

    public function test_customer_order_show_returns_the_order_in_data(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $this->makeOrder($session['customer']['id'], 'ORD-CUS-2');

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders/ORD-CUS-2'))
            ->assertOk()
            ->assertJsonPath('data.order_number', 'ORD-CUS-2');
    }

    public function test_customer_orders_filter_before_pagination_keeps_matching_rows_on_page_one(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $customerId = $session['customer']['id'];

        for ($index = 1; $index <= 16; $index++) {
            $order = $this->makeOrder($customerId, sprintf('ORD-MISS-%02d', $index));
            $order->forceFill([
                'status' => 'cancelled',
                'created_at' => now()->subMinutes($index),
            ])->save();
        }

        foreach (['ORD-HIT-1', 'ORD-HIT-2'] as $offset => $number) {
            $order = $this->makeOrder($customerId, $number);
            $order->forceFill([
                'status' => 'completed',
                'created_at' => now()->subDays(2)->addMinutes($offset),
            ])->save();
        }

        $response = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders?status=completed&page=1'))
            ->assertOk();

        $response->assertJsonPath('meta.total', 2);

        $numbers = array_column($response->json('data'), 'order_number');
        $this->assertCount(2, $numbers);
        $this->assertContains('ORD-HIT-1', $numbers);
        $this->assertContains('ORD-HIT-2', $numbers);
        $this->assertNotContains('ORD-MISS-01', $numbers);
    }

    public function test_customer_orders_support_default_newest_and_oldest_sort(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $customerId = $session['customer']['id'];

        $this->makeOrder($customerId, 'ORD-SORT-NEW')->forceFill(['created_at' => now()->subDay()])->save();
        $this->makeOrder($customerId, 'ORD-SORT-OLD')->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk()
            ->assertJsonPath('data.0.order_number', 'ORD-SORT-NEW');

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders?sort=oldest'))
            ->assertOk()
            ->assertJsonPath('data.0.order_number', 'ORD-SORT-OLD');
    }

    public function test_customer_orders_combine_active_filters_with_and(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $customerId = $session['customer']['id'];

        $this->makeOrder($customerId, 'ORD-AND-STATUS')->forceFill(['status' => 'completed', 'financial_status' => 'pending'])->save();
        $this->makeOrder($customerId, 'ORD-AND-PAYMENT')->forceFill(['status' => 'cancelled', 'financial_status' => 'paid'])->save();
        $this->makeOrder($customerId, 'ORD-AND-FULFILLED')->forceFill([
            'status' => 'completed',
            'financial_status' => 'paid',
            'fulfillment_status' => 'fulfilled',
        ])->save();
        $this->makeOrder($customerId, 'ORD-AND-BOTH')->forceFill([
            'status' => 'completed',
            'financial_status' => 'paid',
            'fulfillment_status' => 'delivered',
        ])->save();

        $response = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders?status=completed&financial_status=paid&fulfillment_status=delivered'))
            ->assertOk();

        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.order_number', 'ORD-AND-BOTH');
    }

    public function test_customer_orders_do_not_include_orders_owned_by_someone_else(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $customerId = $session['customer']['id'];

        $this->makeOrder($customerId, 'ORD-OWNER-MINE')->update(['status' => 'completed']);

        $other = Customer::create([
            'name' => 'Người Khác',
            'email' => 'other@example.test',
            'phone' => '0900999999',
        ]);
        $this->makeOrder($other->id, 'ORD-OWNER-OTHER')->update(['status' => 'completed']);

        $orphan = Order::create([
            'order_number' => 'ORD-OWNER-NONE',
            'customer_id' => null,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000001',
            'grand_total' => 100000,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $orphan->update(['status' => 'completed']);

        $response = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders?status=completed'))
            ->assertOk();

        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.order_number', 'ORD-OWNER-MINE');

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order_number', 'ORD-OWNER-MINE')
            ->assertJsonMissing(['order_number' => 'ORD-OWNER-OTHER'])
            ->assertJsonMissing(['order_number' => 'ORD-OWNER-NONE']);

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders/ORD-OWNER-OTHER'))
            ->assertNotFound();
    }

    public function test_customer_orders_reject_an_invalid_sort_value(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders?sort=unknown'))
            ->assertStatus(422);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function loginWithOtp(): array
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        Mail::fake();

        $this->postJson($this->tenantUrl($domain, 'customer/otp/request'), ['email' => self::EMAIL])
            ->assertOk();

        $code = null;
        Mail::assertSent(CustomerLoginOtpMail::class, function (CustomerLoginOtpMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->app['auth']->forgetGuards();

        $session = $this->postJson($this->tenantUrl($domain, 'customer/otp/verify'), [
            'email' => self::EMAIL,
            'code' => $code,
        ])->assertOk()->json();

        $this->app['auth']->forgetGuards();

        return [$domain, $session];
    }

    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function makeOrder(int $customerId, string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_id' => $customerId,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000000',
            'grand_total' => 100000,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
    }
}
