<?php

namespace Tests\Feature\Contract;

use App\Mail\CustomerLoginOtpMail;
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

        // otp/verify là payload giao thức: giữ phẳng.
        $this->assertArrayHasKey('token', $session);
        $this->assertArrayHasKey('account', $session);
        $this->assertArrayHasKey('customer', $session);
        $this->assertArrayNotHasKey('data', $session);
        $this->assertArrayNotHasKey('password', $session['account']);

        // me thì bọc {data: {account, customer}}.
        $me = $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk();

        $this->assertEnvelope($me);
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
            // Chưa có địa chỉ: object rỗng, không phải list.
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
