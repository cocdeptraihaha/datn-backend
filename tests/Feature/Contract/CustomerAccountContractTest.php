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

    public function test_customer_order_show_returns_the_order_in_data(): void
    {
        [$domain, $session] = $this->loginWithOtp();
        $this->makeOrder($session['customer']['id'], 'ORD-CUS-2');

        $this->withBearer($session['token'])
            ->getJson($this->tenantUrl($domain, 'customer/orders/ORD-CUS-2'))
            ->assertOk()
            ->assertJsonPath('data.order_number', 'ORD-CUS-2');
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
