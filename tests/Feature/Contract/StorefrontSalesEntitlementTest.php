<?php

namespace Tests\Feature\Contract;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\CartItem;
use App\Models\CheckoutQuote;
use App\Models\CheckoutSubmission;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Subscription;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class StorefrontSalesEntitlementTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_unexpired_trial_allows_purchase_but_expired_plan_blocks_growth_and_allows_cart_cleanup(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $sub = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $sub->update(['status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
        $variant = $this->makeCheckoutVariant(stock: 8);
        $session = $this->makeCheckoutCart($variant, 2);
        $item = CartItem::query()->sole();
        $headers = ['X-Cart-Session' => $session];

        $this->getJson($this->tenantUrl($domain, 'storefront-status'))
            ->assertOk()->assertJsonPath('data.open_for_sales', true);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])->assertOk();
        $sub->update(['trial_ends_at' => now()->subSecond()]);

        foreach (['storefront-status', 'shop-info', 'tenant-info'] as $path) {
            $this->getJson($this->tenantUrl($domain, $path))->assertOk()
                ->assertJsonPath('data.status', 'active')
                ->assertJsonPath('data.open_for_sales', false)
                ->assertJsonPath('data.notice.code', 'subscription_required')
                ->assertJsonPath('data.notice.suspended', false)
                ->assertJsonMissingPath('data.notice.reason');
        }
        $this->getJson($this->tenantUrl($domain, 'products'))->assertOk();
        $this->getJson($this->tenantUrl($domain, 'cart'), $headers)
            ->assertOk()->assertJsonPath('data.items.0.quantity', 2);
        $this->postJson($this->tenantUrl($domain, 'cart/items'), ['variant_id' => $variant->id, 'quantity' => 1], $headers)
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->putJson($this->tenantUrl($domain, 'cart/items/'.$item->id), ['quantity' => 3], $headers)
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertSame(2, (int) $item->fresh()->quantity);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertDatabaseCount('checkout_quotes', 1);
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);

        $this->putJson($this->tenantUrl($domain, 'cart/items/'.$item->id), ['quantity' => 1], $headers)
            ->assertOk()->assertJsonPath('data.items.0.quantity', 1);
        $this->deleteJson($this->tenantUrl($domain, 'cart/items/'.$item->id), [], $headers)
            ->assertOk()->assertJsonCount(0, 'data.items');

        // A suspended tenant's original public notice/423 takes precedence.
        $tenant->update(['status' => 'suspended']);
        $this->getJson($this->tenantUrl($domain, 'storefront-status'))->assertOk()
            ->assertJsonPath('data.notice.code', 'tenant_suspended');
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])
            ->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');
        Http::assertNothingSent();
    }

    public function test_expired_plan_blocks_both_checkout_paths_without_side_effects_and_completed_replay_remains_valid(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $sub = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $variant = $this->makeCheckoutVariant(stock: 8);
        $session = $this->makeCheckoutCart($variant, 2);
        Discount::create(['code' => 'EXP-SALES', 'type' => 'fixed', 'value' => 1000, 'usage_limit' => 1]);
        $token = $this->postJson($this->tenantUrl($domain, 'checkout/quote'), [
            'session_id' => $session, 'coupon_code' => 'EXP-SALES',
        ])->assertOk()->json('data.token');
        $payload = $this->makeCheckoutPayload($session, ['quote_token' => $token, 'coupon_code' => 'EXP-SALES']);
        $key = ['Idempotency-Key' => 'closed-then-renewed'];

        // Expiry is enforced on the date itself, even before the scheduler
        // changes the stored status from active to expired.
        $sub->update(['ends_at' => now()->subSecond()]);
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $key)
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload)
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('checkout_submissions', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('discount_redemptions', 0);
        $this->assertDatabaseCount('checkout_quotes', 1);
        $this->assertNull(CheckoutQuote::query()->sole()->order_id);
        $this->assertSame(2, (int) CartItem::query()->sole()->quantity);
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);

        $sub->update(['ends_at' => now()->addMonth()]);
        $created = $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $key)->assertCreated();
        $orderId = $created->json('data.id');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('discount_redemptions', 1);
        $this->assertSame(6, (int) $variant->fresh()->stock_quantity);
        $sub->update(['ends_at' => now()->subSecond()]);

        // The already completed idempotency record is not a new sale: it
        // still returns the same order, even with the cart gone.
        $this->postJson($this->tenantUrl($domain, 'checkout'), $payload, $key)
            ->assertCreated()->assertJsonPath('data.id', $orderId);
        $this->postJson($this->tenantUrl($domain, 'checkout'), array_replace($payload, ['customer_name' => 'Different buyer']), $key)
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_conflict');
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(1, CheckoutSubmission::query()->count());
        $this->assertSame(1, InventoryReservation::query()->count());
        $this->assertSame(1, DiscountRedemption::query()->count());
        $this->assertSame(6, (int) $variant->fresh()->stock_quantity);
        $this->getJson($this->tenantUrl($domain, 'orders/'.$created->json('data.order_number')))->assertOk();
    }

    public function test_no_plan_and_not_started_plan_cannot_create_new_sales(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $sub = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $variant = $this->makeCheckoutVariant(stock: 5);
        $session = $this->makeCheckoutCart($variant);
        $sub->update(['starts_at' => now()->addDay()]);
        $this->postJson($this->tenantUrl($domain, 'checkout/quote'), ['session_id' => $session])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $sub->delete();
        $this->getJson($this->tenantUrl($domain, 'storefront-status'))->assertOk()
            ->assertJsonPath('data.open_for_sales', false)->assertJsonPath('data.notice.code', 'subscription_required');
        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($session))
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_existing_qr_order_can_resume_and_settle_after_subscription_expiry(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $sub = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        config(['services.sepay_bank_hub' => [
            'enabled' => true, 'simulation_enabled' => false,
            'client_id' => 'sandbox-id', 'client_secret' => 'sandbox-secret', 'ipn_key' => 'sandbox-ipn-key',
        ]]);
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422', 'bank_name' => 'MBBank', 'qr_status' => 'ready',
            'account_number' => '0123456789', 'account_holder' => 'TEST HOLDER',
            'accounts_checked_at' => now(),
        ]);
        [$account, $customer] = $this->createCustomerAccountFixture('existing-sales@example.test');
        $accountToken = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $variant = $this->makeCheckoutVariant(stock: 5);
        $session = $this->makeCheckoutCart($variant);
        $this->flushHeaders();
        Auth::forgetGuards();
        $created = $this->withToken($accountToken)->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($session, [
            'payment_method' => 'banking',
        ]), ['Idempotency-Key' => 'existing-qr'])->assertCreated();
        $order = Order::query()->findOrFail($created->json('data.id'));
        $this->assertSame($customer->id, $order->customer_id);
        $sub->update(['ends_at' => now()->subSecond()]);

        $this->flushHeaders();
        Auth::forgetGuards();
        $resume = $this->withToken($accountToken)
            ->postJson($this->tenantUrl($domain, 'customer/orders/'.$order->id.'/payment/resume'))
            ->assertOk();
        $payment = BankHubPayment::query()->where('order_id', $order->id)->sole();
        $paymentToken = $resume->json('meta.bank_hub_payment_token');
        $this->assertNotEmpty($paymentToken);
        $this->getJson($this->tenantUrl($domain, 'checkout/sepay-bank-hub/status'), ['X-Payment-Token' => $paymentToken])
            ->assertOk()->assertJsonPath('data.status', 'pending');

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->postJson('http://localhost/api/webhooks/sepay-bank-hub', [
            'transfer_type' => 'credit',
            'transaction_id' => 'ENTITLEMENT-OLD-ORDER-TX',
            'bank_account_xid' => $connection->account_xid,
            'account_number' => $connection->account_number,
            'amount' => $payment->amount_vnd,
            'content' => $payment->transfer_code,
        ], ['Authorization' => 'Apikey sandbox-ipn-key'])->assertOk();
        $this->assertSame('paid', $order->fresh()->financial_status);

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->withToken($accountToken)->getJson($this->tenantUrl($domain, 'customer/orders/'.$order->order_number))
            ->assertOk();
        Http::assertNothingSent();
    }
}
