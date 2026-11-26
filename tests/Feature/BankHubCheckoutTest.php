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
            'client_id' => 'sandbox-id',
            'client_secret' => 'sandbox-secret',
            'ipn_key' => 'sandbox-ipn-key',
        ]]);
    }

    public function test_linked_shop_rejects_new_qr_orders_and_a_matching_deposit_updates_an_existing_order(): void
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

        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH))->assertNotFound();
        $this->getJson($this->tenantUrl($domain, self::CHECKOUT_PATH.'/'.Str::random(48)))->assertNotFound();
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload())
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('carts', 1);

        $payment = $this->existingPayment(BankHubConnection::where('tenant_id', $tenant->id)->firstOrFail());
        $orderId = $payment->order_id;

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
            ->assertJsonPath('order.financial_status', 'paid')->assertJsonPath('order.uses_bank_hub', true);
        $this->assertDatabaseHas('bank_hub_payments', ['order_id' => $orderId, 'transaction_id' => $ipn['transaction_id']]);
        $this->assertDatabaseCount('bank_hub_payments', 1);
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

    private function existingPayment(BankHubConnection $connection): BankHubPayment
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
            'token_hash' => hash('sha256', Str::random(48)),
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
