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
            ->assertJsonPath('data.province_code', 1)
            ->assertJsonPath('meta.addresses.0.street', '12 Lý Thái Tổ')
            ->assertJsonPath('meta.addresses.0.is_default', true);
    }

    public function test_addresses_keep_the_original_validation_rules(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['address' => ['city' => 'Hà Nội']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address.street', 'address.ward']);
    }

    public function test_addresses_array_stores_the_address_book_and_syncs_the_legacy_default(): void
    {
        [$domain, $session] = $this->loginWithOtp();

        $response = $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), [
                'addresses' => [
                    [
                        'id' => '11111111-1111-4111-8111-111111111111',
                        'name' => 'Nguyễn A', 'phone' => '0900000001',
                        'street' => '12 Lý Thái Tổ', 'city' => 'Hà Nội', 'ward' => 'Tràng Tiền',
                        'province_code' => 1, 'ward_code' => 2, 'is_default' => true,
                    ],
                    [
                        'id' => '22222222-2222-4222-8222-222222222222',
                        'name' => 'Nguyễn B', 'phone' => '0900000002',
                        'street' => '34 Hai Bà Trưng', 'city' => 'Hồ Chí Minh', 'ward' => 'Bến Nghé',
                        'province_code' => 3, 'ward_code' => 4, 'is_default' => false,
                    ],
                ],
            ])->assertOk();

        $this->assertEnvelope($response, ['addresses']);
        $response->assertJsonPath('data.street', '12 Lý Thái Tổ')
            ->assertJsonPath('data.city', 'Hà Nội')
            ->assertJsonPath('meta.addresses.0.id', '11111111-1111-4111-8111-111111111111')
            ->assertJsonPath('meta.addresses.1.is_default', false)
            ->assertJsonPath('meta.addresses.1.street', '34 Hai Bà Trưng');

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/addresses'))
            ->assertOk()
            ->assertJsonPath('data.street', '12 Lý Thái Tổ')
            ->assertJsonCount(2, 'meta.addresses')
            ->assertJsonPath('meta.addresses.0.is_default', true);
    }

    public function test_addresses_array_requires_exactly_one_default_unless_empty(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $address = [
            'id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Nguyễn A', 'phone' => '0900000001',
            'street' => '12 Lý Thái Tổ', 'city' => 'Hà Nội', 'ward' => 'Tràng Tiền',
            'province_code' => 1, 'ward_code' => 2,
        ];

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => [$address + ['is_default' => false]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['addresses']);

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => [
                $address + ['is_default' => true],
                ['id' => '22222222-2222-4222-8222-222222222222'] + $address + ['is_default' => true],
            ]])->assertUnprocessable()
            ->assertJsonValidationErrors(['addresses']);

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => []])
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.addresses', []);
    }

    public function test_legacy_address_roundtrip_preserves_recipient_and_other_multi_address_entries(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $legacyAddress = [
            'street' => '12 Lý Thái Tổ', 'city' => 'Hà Nội', 'ward' => 'Tràng Tiền',
            'province_code' => 1, 'ward_code' => 2,
        ];

        $legacy = $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['address' => $legacyAddress])
            ->assertOk();

        $legacyId = $legacy->json('meta.addresses.0.id');
        $this->assertIsString($legacyId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $legacyId,
        );
        $legacy->assertJsonCount(1, 'meta.addresses')->assertJsonPath('meta.addresses.0.is_default', true);

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), [
                'addresses' => [
                    [
                        'id' => '11111111-1111-4111-8111-111111111111', 'is_default' => true,
                        'name' => 'Nguyễn A', 'phone' => '0900000001',
                    ] + $legacyAddress,
                    [
                        'id' => '22222222-2222-4222-8222-222222222222', 'is_default' => false,
                        'name' => 'Nguyễn B', 'phone' => '+84 900 000 002',
                        'street' => '34 Hai Bà Trưng', 'city' => 'Hồ Chí Minh', 'ward' => 'Bến Nghé',
                        'province_code' => 3, 'ward_code' => 4,
                    ],
                ],
            ])->assertOk()->assertJsonCount(2, 'meta.addresses');

        $updated = $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), [
                'address' => ['street' => '99 Nguyễn Huệ'] + $legacyAddress,
            ])->assertOk();

        $updated->assertJsonPath('data.street', '99 Nguyễn Huệ')
            ->assertJsonCount(2, 'meta.addresses')
            ->assertJsonPath('meta.addresses.0.id', '11111111-1111-4111-8111-111111111111')
            ->assertJsonPath('meta.addresses.0.name', 'Nguyễn A')
            ->assertJsonPath('meta.addresses.0.phone', '0900000001')
            ->assertJsonPath('meta.addresses.0.street', '99 Nguyễn Huệ')
            ->assertJsonPath('meta.addresses.0.is_default', true)
            ->assertJsonPath('meta.addresses.1.id', '22222222-2222-4222-8222-222222222222')
            ->assertJsonPath('meta.addresses.1.name', 'Nguyễn B')
            ->assertJsonPath('meta.addresses.1.street', '34 Hai Bà Trưng')
            ->assertJsonPath('meta.addresses.1.is_default', false);

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/addresses'))
            ->assertOk()
            ->assertJsonPath('data.street', '99 Nguyễn Huệ')
            ->assertJsonPath('meta.addresses.0.street', '99 Nguyễn Huệ')
            ->assertJsonPath('meta.addresses.1.street', '34 Hai Bà Trưng');
    }

    public function test_addresses_array_rejects_duplicate_ids_and_invalid_frontend_phone_formats(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $base = [
            'name' => 'Nguyễn A', 'street' => '12 Lý Thái Tổ', 'city' => 'Hà Nội',
            'ward' => 'Tràng Tiền', 'province_code' => 1, 'ward_code' => 2,
        ];

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => [
                ['id' => '11111111-1111-4111-8111-111111111111', 'phone' => '0900000001', 'is_default' => true] + $base,
                ['id' => '11111111-1111-4111-8111-111111111111', 'phone' => '0900000002', 'is_default' => false] + $base,
            ]])->assertUnprocessable()->assertJsonValidationErrors(['addresses.1.id']);

        foreach (['12345', '0901234567x', '+84+901234567', '09000000000000000'] as $phone) {
            $this->withBearer($session['token'])
                ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => [
                    ['id' => '11111111-1111-4111-8111-111111111111', 'phone' => $phone, 'is_default' => true] + $base,
                ]])->assertUnprocessable()->assertJsonValidationErrors(['addresses.0.phone']);
        }

        $this->withBearer($session['token'])
            ->putJson($this->tenantUrl($domain, 'customer/addresses'), ['addresses' => [
                ['id' => '11111111-1111-4111-8111-111111111111', 'phone' => '(028) 3822-1234', 'is_default' => true] + $base,
            ]])->assertOk()->assertJsonPath('meta.addresses.0.phone', '(028) 3822-1234');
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
