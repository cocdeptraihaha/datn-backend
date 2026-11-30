<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class BankHubCheckoutTest extends TenantApiTestCase
{
    private const ADMIN_PATH = 'admin/payments/sepay-bank-hub';

    private const CHECKOUT_PATH = 'checkout/sepay-bank-hub';

    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sepay_bank_hub' => [
            'enabled' => true,
            'simulation_enabled' => true,
            'client_id' => 'sandbox-id',
            'client_secret' => 'sandbox-secret',
            'ipn_key' => 'sandbox-ipn-key',
        ]]);
    }

    public function test_linked_shop_creates_a_qr_order_and_confirms_a_matching_deposit_once(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $companyId = Str::uuid()->toString();
        $accountId = Str::uuid()->toString();
        $hostedLink = 'https://bankhub.sepay.vn/link/'.Str::uuid();

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/company?*' => Http::response(['data' => []]),
            self::BASE_URL.'/company/create' => Http::response(['data' => ['xid' => $companyId]], 201),
            self::BASE_URL.'/company/edit/'.$companyId => Http::response(['code' => 200]),
            self::BASE_URL.'/link-token/create' => Http::response(['hosted_link_url' => $hostedLink], 201),
            self::BASE_URL.'/bank-account?*' => Http::response(['data' => [[
                'company_xid' => $companyId,
                'xid' => $accountId,
                'bank_bin' => '970422',
                'brand_name' => 'MBBank',
                'account_number' => '0123456789',
                'account_holder_name' => 'NGUYEN VAN A',
                'active' => '1',
                'bank_api_connected' => '1',
            ]]]),
        ]);

        $this->postJson($this->adminUrl(self::ADMIN_PATH.'/link'))->assertOk()->assertJsonPath('data.hosted_link_url', $hostedLink);
        $this->getJson($this->adminUrl(self::ADMIN_PATH))->assertOk()->assertJsonPath('data.account.last_four', '6789');
        $this->assertDatabaseHas('bank_hub_connections', ['tenant_id' => $tenant->id, 'account_xid' => $accountId]);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/company/edit/'.$companyId
            && $request['transaction_amount'] === 'Unlimited');
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/link-token/create'
            && $request['company_xid'] === $companyId && $request['purpose'] === 'LINK_BANK_ACCOUNT');

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))
            ->assertOk()->assertExactJson(['data' => ['available' => true]]);
        $payload = $this->checkoutPayload();
        $checkoutHeaders = ['Idempotency-Key' => 'bank-hub-checkout-test'];
        $checkout = $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $checkoutHeaders)
            ->assertCreated()->assertJsonPath('data.payment_method', 'banking');
        $token = $checkout->json('meta.bank_hub_payment_token');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $checkoutHeaders)
            ->assertCreated()->assertJsonPath('meta.bank_hub_payment_token', $token);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('carts', 0);
        $this->assertDatabaseHas('product_variants', ['sku' => 'BANK-QR', 'stock_quantity' => 3]);
        $this->assertDatabaseCount('bank_hub_payments', 1);

        $payment = BankHubPayment::query()->sole();
        $this->assertSame(hash('sha256', $token), $payment->token_hash);
        $orderId = $payment->order_id;
        $statusUrl = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/status');
        $statusHeaders = ['X-Payment-Token' => $token];
        $this->getJson($statusUrl)->assertNotFound();
        $this->getJson($statusUrl, ['X-Payment-Token' => str_repeat('0', 64)])->assertNotFound();
        $status = $this->getJson($statusUrl, $statusHeaders)
            ->assertOk()
            ->assertJsonPath('data.order_number', $checkout->json('data.order_number'))
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_simulate', true)
            ->assertJsonPath('data.amount_vnd', 240000)
            ->assertJsonMissingPath('data.customer_phone');
        $qr = parse_url($status->json('data.qr_url'));
        parse_str($qr['query'], $qrFields);
        $this->assertSame('vietqr.app', $qr['host']);
        $this->assertSame('0123456789', $qrFields['acc']);
        $this->assertSame('970422', $qrFields['bank']);
        $this->assertSame('240000', $qrFields['amount']);
        $this->assertSame($payment->transfer_code, $qrFields['des']);

        $this->putJson($this->adminUrl('admin/orders/'.$orderId.'/status'), ['financial_status' => 'paid'])->assertUnprocessable();
        $ipn = [
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'sandbox-transaction-1',
            'amount' => 240000,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ];

        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $ipn)->assertUnauthorized();
        $this->notify(array_replace($ipn, ['amount' => 239999]));
        $this->notify(array_replace($ipn, ['bank_account_xid' => Str::uuid()->toString()]));
        $this->notify(array_replace($ipn, ['transfer_type' => 'debit']));
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'financial_status' => 'pending']);

        $this->notify($ipn);
        $this->notify($ipn);
        $this->getJson($this->adminUrl('admin/orders/'.$orderId))->assertOk()
            ->assertJsonPath('data.financial_status', 'paid')->assertJsonPath('data.uses_bank_hub', true);
        $this->assertDatabaseHas('bank_hub_payments', ['order_id' => $orderId, 'transaction_id' => $ipn['transaction_id']]);
        $this->assertDatabaseCount('bank_hub_payments', 1);
        $this->getJson($statusUrl, $statusHeaders)->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.qr_url', null)
            ->assertJsonPath('data.can_simulate', false);
    }

    public function test_unlinked_shop_rejects_banking_and_vnpay_without_consuming_the_cart(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        Http::preventStrayRequests();
        $payload = $this->checkoutPayload();

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))
            ->assertOk()->assertExactJson(['data' => ['available' => false]]);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->postJson($this->tenantUrl($domain, 'checkout'), array_replace($payload, ['payment_method' => 'vnpay']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertDatabaseHas('carts', ['session_id' => $payload['session_id']]);
        $this->assertDatabaseHas('product_variants', ['sku' => 'BANK-QR', 'stock_quantity' => 5]);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_staff_cannot_manage_bank_hub(): void
    {
        $this->actingAsTenantRole('staff');
        Http::preventStrayRequests();

        $this->getJson($this->adminUrl(self::ADMIN_PATH))->assertForbidden();
        $this->postJson($this->adminUrl(self::ADMIN_PATH.'/link'))->assertForbidden();
    }

    public function test_cancelled_order_does_not_accept_a_late_deposit(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        $accountId = Str::uuid()->toString();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => $accountId,
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);

        $payment = $this->existingPayment($connection);
        $id = $payment->order_id;

        $this->putJson($this->adminUrl('admin/orders/'.$id.'/status'), ['status' => 'cancelled'])->assertOk();
        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'late-sandbox-deposit',
            'amount' => 240000,
            'payment_code' => $payment->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'cancelled', 'financial_status' => 'pending']);
    }

    public function test_sandbox_simulation_posts_the_persisted_payment_and_only_ipn_marks_it_paid(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $accountId = Str::uuid()->toString();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => $accountId,
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
        $token = str_repeat('a', 64);
        $payment = $this->existingPayment($connection, $token);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::response(['code' => 200], 201),
        ]);

        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        $this->postJson($url, $body)->assertNotFound();
        $this->postJson($url, $body, ['X-Payment-Token' => str_repeat('0', 64)])->assertNotFound();
        $this->postJson($url, ['order_number' => 'ORD-OTHER'], $headers)->assertNotFound();
        [, , $otherDomain] = $this->actingAsTenantRole();
        $this->postJson($this->tenantUrl($otherDomain, self::CHECKOUT_PATH.'/simulate'), $body, $headers)->assertNotFound();

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', true);
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status').'?order_number=WRONG', $headers)
            ->assertNotFound();

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)->assertJsonPath('data.accepted', true)->assertJsonPath('data.duplicate', false);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/transaction/create'
            && $request['bank_account_xid'] === $accountId
            && $request['transfer_type'] === 'credit'
            && (int) $request['amount'] === 240000
            && $request['transaction_content'] === $payment->transfer_code);

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)->assertJsonPath('data.duplicate', true);
        Http::assertSentCount(2);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => $accountId,
            'account_number' => '0123456789',
            'transaction_id' => 'sandbox-simulated-1',
            'amount' => 240000,
            'content' => 'Thanh toan '.$payment->transfer_code,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->postJson($url, $body, $headers)->assertNotFound();
    }

    public function test_sandbox_simulation_gate_follows_the_config_flag_and_allows_retry(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422',
            'bank_name' => 'MBBank',
            'account_number' => '0123456789',
            'account_holder' => 'NGUYEN VAN A',
            'accounts_checked_at' => now(),
        ]);
        $token = str_repeat('b', 64);
        $payment = $this->existingPayment($connection, $token);
        $url = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/simulate');
        $headers = ['X-Payment-Token' => $token];
        $body = ['order_number' => $payment->order->order_number];

        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/token' => Http::response(['access_token' => 'sandbox-token'], 201),
            self::BASE_URL.'/transaction/create' => Http::sequence()
                ->push(['message' => 'provider unavailable'], 503)
                ->push(['code' => 200], 201),
        ]);

        config(['services.sepay_bank_hub.simulation_enabled' => false]);
        $this->postJson($url, $body, $headers)->assertNotFound();
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', false);

        config(['services.sepay_bank_hub.simulation_enabled' => true]);
        $this->app['env'] = 'production';
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/status'), $headers)
            ->assertOk()->assertJsonPath('data.can_simulate', true);
        $this->postJson($url, $body, $headers)->assertStatus(502);
        $this->app['env'] = 'testing';

        $this->postJson($url, $body, $headers)
            ->assertStatus(202)->assertJsonPath('data.duplicate', false);

        $creates = collect(Http::recorded())
            ->filter(fn (array $pair): bool => $pair[0]->url() === self::BASE_URL.'/transaction/create');
        $this->assertCount(2, $creates);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);

        $statusUrl = $this->tenantUrl($domain, self::CHECKOUT_PATH.'/status');
        $payment->order->update(['financial_status' => 'refunded']);
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);

        $payment->order->update(['financial_status' => 'pending']);
        $connection->update(['account_xid' => Str::uuid()->toString()]);
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);
        $this->postJson($url, $body, $headers)->assertNotFound();

        $connection->delete();
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.can_simulate', false);
    }

    private function existingPayment(BankHubConnection $connection, ?string $token = null): BankHubPayment
    {
        $order = Order::create([
            'order_number' => 'ORD-BANK-HUB',
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ]);

        return $order->bankHubPayment()->create([
            'transfer_code' => 'BH'.$connection->id.'X0123456789ABCDEF',
            'token_hash' => hash('sha256', $token ?? Str::random(48)),
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
            'amount_vnd' => 240000,
        ]);
    }

    private function notify(array $transaction): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $transaction, [
            'Authorization' => 'Apikey sandbox-ipn-key',
        ])->assertOk()->assertExactJson(['success' => true]);
    }

    private function checkoutPayload(): array
    {
        $product = Product::create(['name' => 'Bank Hub order', 'slug' => 'bank-hub-order']);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'BANK-QR', 'price' => 120000, 'stock_quantity' => 5,
        ]);
        $cart = Cart::create(['session_id' => 'bank-hub-cart']);
        $cart->items()->create(['variant_id' => $variant->id, 'quantity' => 2]);

        return [
            'session_id' => $cart->session_id,
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
        ];
    }
}
