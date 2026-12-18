<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\InventoryLevel;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class PaymentExpiryAndResumeTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sepay_bank_hub' => [
                'enabled' => true,
                'simulation_enabled' => false,
                'client_id' => 'sandbox-id',
                'client_secret' => 'sandbox-secret',
                'ipn_key' => 'sandbox-ipn-key',
            ],
            'payment_expiry.bank_hub_ttl_minutes' => 15,
        ]);
    }

    public function test_creation_sets_the_configured_deadline_only_for_new_pending_banking_orders(): void
    {
        $this->actingAsTenantRole('owner');
        $this->travelTo(now()->startOfMinute());
        config(['payment_expiry.bank_hub_ttl_minutes' => 10]);

        $pending = $this->createBankingOrder();
        $payment = $this->attachPayment($pending);

        $this->assertNotNull($payment->expires_at);
        $this->assertTrue($payment->expires_at->equalTo(now()->addMinutes(10)));

        $paid = $this->createBankingOrder(['financial_status' => 'paid']);
        $this->assertNull($this->attachPayment($paid)->expires_at);

        $cancelled = $this->createBankingOrder(['status' => 'cancelled']);
        $this->assertNull($this->attachPayment($cancelled)->expires_at);

        $cod = $this->createBankingOrder(['payment_method' => 'cod']);
        $this->assertNull($this->attachPayment($cod)->expires_at);
    }

    public function test_expiry_command_cancels_due_order_and_restores_stock_and_voucher_exactly_once(): void
    {
        Mail::fake();
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $this->createConnection($tenant->id);

        $product = Product::create([
            'name' => 'Limited stock product',
            'slug' => 'limited-'.uniqid(),
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'EXP-'.uniqid(),
            'price' => 120000,
            'stock_quantity' => 5,
        ]);
        Discount::create([
            'code' => 'EXPIRE-ONCE',
            'type' => 'percentage',
            'value' => '10.00',
            'usage_limit' => 1,
        ]);
        $cart = Cart::create(['session_id' => 'expire-cart-'.uniqid()]);
        $cart->items()->create(['variant_id' => $variant->id, 'quantity' => 2]);

        $this->postJson($this->tenantUrl($domain, 'checkout'), [
            'session_id' => $cart->session_id,
            'customer_name' => 'Expiring Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'coupon_code' => 'EXPIRE-ONCE',
        ], ['Idempotency-Key' => 'expire-checkout-'.uniqid()])->assertCreated();

        $order = Order::firstOrFail();
        $payment = BankHubPayment::where('order_id', $order->id)->firstOrFail();
        $this->assertNotNull($payment->expires_at);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
        $this->assertSame(1, DiscountRedemption::where('order_id', $order->id)->count());
        $this->assertSame('reserved', InventoryReservation::where('checkout_id', $order->order_number)->firstOrFail()->status);

        $this->travel(16)->minutes();
        $this->artisan('payments:expire-bank-hub')->assertSuccessful();

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('pending', $order->financial_status);
        $this->assertNotNull($order->cancelled_at);
        $this->assertNull($payment->fresh()->transaction_id);

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $level = InventoryLevel::where('variant_id', $variant->id)->firstOrFail();
        $this->assertSame(0, (int) $level->committed);
        $this->assertSame(5, (int) $level->available);
        $this->assertSame('released', InventoryReservation::where('checkout_id', $order->order_number)->firstOrFail()->status);
        $this->assertSame(0, DiscountRedemption::where('order_id', $order->id)->count());

        $cancelledAt = $order->cancelled_at->toIso8601String();
        $this->travel(1)->minutes();
        $this->artisan('payments:expire-bank-hub')->assertSuccessful();

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(0, DiscountRedemption::where('order_id', $order->id)->count());
        $this->assertSame($cancelledAt, $order->fresh()->cancelled_at->toIso8601String());

        $retryCart = Cart::create(['session_id' => 'retry-cart-'.uniqid()]);
        $retryCart->items()->create(['variant_id' => $variant->id, 'quantity' => 1]);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $retryCart->session_id,
            'coupon_code' => 'EXPIRE-ONCE',
        ])->assertOk()->assertJsonPath('data.discount.code', 'EXPIRE-ONCE');
    }

    public function test_expiry_skips_paid_settled_legacy_future_and_dispatched_orders(): void
    {
        $this->actingAsTenantRole('owner');
        $past = now()->subMinute();

        $legacy = $this->createBankingOrder();
        $legacyPayment = $this->attachPayment($legacy);
        DB::table('bank_hub_payments')->where('order_id', $legacy->id)->update(['expires_at' => null]);

        $future = $this->createBankingOrder();
        $this->attachPayment($future, overrides: ['expires_at' => now()->addMinutes(5)]);

        $paid = $this->createBankingOrder(['financial_status' => 'paid']);
        $this->attachPayment($paid, overrides: ['expires_at' => $past]);

        $settled = $this->createBankingOrder();
        $this->attachPayment($settled, overrides: ['expires_at' => $past, 'transaction_id' => 'TX-'.Str::random(8)]);

        $dispatched = $this->createBankingOrder([
            'status' => 'confirmed',
            'fulfillment_status' => 'fulfilled',
        ]);
        $this->attachPayment($dispatched, overrides: ['expires_at' => $past]);

        $this->artisan('payments:expire-bank-hub')->assertSuccessful();

        foreach ([$legacy, $future, $settled] as $order) {
            $this->assertSame('open', $order->fresh()->status);
            $this->assertNull($order->fresh()->cancelled_at);
        }
        $this->assertSame('paid', $paid->fresh()->financial_status);
        $this->assertSame('open', $paid->fresh()->status);
        $this->assertSame('confirmed', $dispatched->fresh()->status);
        $this->assertNull($dispatched->fresh()->cancelled_at);
        $this->assertNull($legacyPayment->fresh()->expires_at);
    }

    public function test_authenticated_customer_resumes_pending_payment_with_rotated_token_and_checkout_meta(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$account, $customer] = $this->createCustomerAccount('resume-owner@example.test');
        $customerToken = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $order = $this->createBankingOrder(['customer_id' => $customer->id], $customer);
        $expiresAt = now()->addMinutes(15)->startOfSecond();
        $oldToken = str_repeat('a', 64);
        $this->attachPayment($order, $oldToken, ['expires_at' => $expiresAt]);

        $response = $this->requestWithToken($customerToken)
            ->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('meta.payment_url', null);

        $newToken = $response->json('meta.bank_hub_payment_token');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $newToken);
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($expiresAt->toIso8601String(), $response->json('meta.expires_at'));

        $payment = BankHubPayment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(hash('sha256', $newToken), $payment->token_hash);
        $this->assertNotNull($payment->token_nonce);
        $this->assertSame($newToken, $payment->deriveRawToken());

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub/status'), [
            'X-Payment-Token' => $oldToken,
        ])->assertNotFound();

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub/status'), [
            'X-Payment-Token' => $newToken,
        ])->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_resume_requires_customer_ownership_and_matching_tenant(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [, $customer] = $this->createCustomerAccount('owner-a@example.test');
        $this->createCustomerAccount('owner-b@example.test');
        $otherAccount = CustomerAccount::where('email', 'owner-b@example.test')->firstOrFail();
        $otherToken = $otherAccount->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $order = $this->createBankingOrder(['customer_id' => $customer->id], $customer);
        $oldToken = str_repeat('b', 64);
        $this->attachPayment($order, $oldToken);

        // A merchant session actor is rejected by customer.auth.
        $this->flushHeaders();
        $this->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))->assertForbidden();

        // Unauthenticated requests are rejected.
        $this->flushHeaders();
        Auth::forgetGuards();
        $this->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))->assertUnauthorized();

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->withToken($otherToken)
            ->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))
            ->assertNotFound();

        $this->assertSame(hash('sha256', $oldToken), BankHubPayment::where('order_id', $order->id)->firstOrFail()->token_hash);

        [, , $otherDomain] = $this->actingAsTenantRole('owner');
        $this->flushHeaders();
        Auth::forgetGuards();
        $this->withToken($otherToken)
            ->postJson($this->tenantUrl($otherDomain, 'customer/orders/'.$order->id.'/payment/resume'))
            ->assertForbidden();
    }

    public function test_resume_rejects_expired_cancelled_and_paid_orders_without_rotating_the_token(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$account, $customer] = $this->createCustomerAccount('resume-states@example.test');
        $customerToken = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;

        $cases = [
            'expired' => [$this->createBankingOrder(['customer_id' => $customer->id], $customer), ['expires_at' => now()->subMinute()], 'payment_expired'],
            'cancelled' => [$this->createBankingOrder(['customer_id' => $customer->id, 'status' => 'cancelled'], $customer), ['expires_at' => now()->addMinutes(15)], 'payment_not_resumable'],
            'paid' => [$this->createBankingOrder(['customer_id' => $customer->id, 'financial_status' => 'paid'], $customer), ['expires_at' => now()->addMinutes(15)], 'payment_not_resumable'],
            'settled' => [$this->createBankingOrder(['customer_id' => $customer->id], $customer), ['expires_at' => now()->addMinutes(15), 'transaction_id' => 'TX-'.Str::random(8)], 'payment_not_resumable'],
        ];

        foreach (array_values($cases) as $index => [$order, $paymentOverrides, $expectedCode]) {
            $token = str_pad(dechex($index + 1), 64, 'c', STR_PAD_LEFT);
            $this->attachPayment($order, $token, $paymentOverrides);
            $before = BankHubPayment::where('order_id', $order->id)->firstOrFail()->token_hash;

            $this->requestWithToken($customerToken)
                ->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))
                ->assertStatus(409)
                ->assertJsonPath('code', $expectedCode);

            $this->assertSame($before, BankHubPayment::where('order_id', $order->id)->firstOrFail()->token_hash);
        }
    }

    private function requestWithToken(string $token): self
    {
        $this->flushHeaders();
        Auth::forgetGuards();

        return $this->withToken($token);
    }

    private function createConnection(string $tenantId): BankHubConnection
    {
        return BankHubConnection::create([
            'tenant_id' => $tenantId,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
    }

    private function createBankingOrder(array $overrides = [], ?Customer $customer = null): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-'.Str::upper(Str::random(8)),
            'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'Checkout Customer',
            'customer_phone' => $customer?->phone ?? '0901234567',
            'customer_email' => $customer?->email,
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ], $overrides));
    }

    private function attachPayment(Order $order, ?string $rawToken = null, array $overrides = []): BankHubPayment
    {
        $rawToken ??= str_repeat('d', 32).bin2hex(random_bytes(16));
        $rawToken = substr($rawToken, 0, 64);

        return $order->bankHubPayment()->create(array_merge([
            'transfer_code' => 'BH1X'.strtoupper(bin2hex(random_bytes(8))),
            'token_hash' => hash('sha256', $rawToken),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'amount_vnd' => 240000,
        ], $overrides));
    }

    /**
     * @return array{0: CustomerAccount, 1: Customer}
     */
    private function createCustomerAccount(string $email): array
    {
        $account = CustomerAccount::create([
            'name' => 'Khách Kiểm Thử',
            'email' => $email,
            'phone' => '0901234567',
            'password' => 'password',
        ]);

        $customer = Customer::create([
            'customer_account_id' => $account->id,
            'name' => 'Khách Kiểm Thử',
            'email' => $email,
            'phone' => '0901234567',
        ]);

        return [$account, $customer];
    }
}
