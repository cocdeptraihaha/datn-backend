<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TenantApiTestCase;

class CheckoutCartFlowTest extends TenantApiTestCase
{
    public function test_cart_items_can_be_added_updated_and_removed_and_stock_limit_is_enforced(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->createVariant(stock: 5);
        $sessionId = 'cart-flow-session';
        $headers = ['X-Cart-Session' => $sessionId];
        $url = $this->tenantUrl($domain, 'cart/items');

        $this->postJson($url, [
            'variant_id' => $variant->id,
            'quantity' => 2,
            'price' => 1,
        ], $headers)->assertOk()
            ->assertJsonPath('data.items.0.quantity', 2);

        $item = CartItem::firstOrFail();
        $this->putJson($url.'/'.$item->id, ['quantity' => 4], $headers)
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', 4);

        $this->putJson($url.'/'.$item->id, ['quantity' => 6], $headers)
            ->assertUnprocessable();
        $this->assertSame(4, $item->fresh()->quantity);
        $this->assertSame(5, $variant->fresh()->stock_quantity);

        $this->deleteJson($url.'/'.$item->id, [], $headers)
            ->assertOk()
            ->assertJsonPath('data.items', []);
        $this->assertDatabaseMissing('cart_items', ['id' => $item->id]);
    }

    public function test_checkout_uses_current_variant_price_creates_order_deducts_stock_and_clears_cart(): void
    {
        Mail::fake();
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->createVariant(price: 125, stock: 8);
        $cart = $this->createCart($variant, quantity: 2, sessionId: 'price-check-session');
        $variant->update(['price' => 175]);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload($cart->session_id) + [
            'price' => 0.01,
            'unit_price' => 0.01,
            'total' => 0.02,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.payment_method', 'cod')
            ->assertJsonPath('data.subtotal', '350.00')
            ->assertJsonPath('data.grand_total', '350.00')
            ->assertJsonPath('data.items.0.price', '175.00')
            ->assertJsonPath('data.items.0.total', '350.00');

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart->id]);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
        Mail::assertQueued(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($response) {
            return $mail->order->order_number === $response->json('data.order_number');
        });
    }

    public function test_insufficient_stock_checkout_leaves_no_order_or_stock_deduction(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->createVariant(stock: 2);
        $cart = $this->createCart($variant, quantity: 3, sessionId: 'insufficient-stock-session');

        $this->postJson($this->tenantUrl($domain, 'checkout'), $this->checkoutPayload($cart->session_id))
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'không đủ tồn kho'));

        $this->assertSame(2, $variant->fresh()->stock_quantity);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, OrderItem::count());
        $this->assertDatabaseHas('carts', ['id' => $cart->id]);
        $this->assertDatabaseHas('cart_items', ['cart_id' => $cart->id, 'quantity' => 3]);
    }

    public function test_duplicate_checkout_with_same_idempotency_key_creates_one_order_and_deducts_stock_once(): void
    {
        Cache::flush();
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->createVariant(stock: 7);
        $cart = $this->createCart($variant, quantity: 2, sessionId: 'idempotent-checkout-session');
        $url = $this->tenantUrl($domain, 'checkout');
        $payload = $this->checkoutPayload($cart->session_id);
        $headers = ['Idempotency-Key' => 'checkout-once-'.fake()->uuid()];

        $first = $this->postJson($url, $payload, $headers)->assertCreated();
        $second = $this->postJson($url, $payload, $headers)->assertCreated();

        $this->assertSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
        $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
    }

    public function test_distinct_guest_sessions_with_same_idempotency_key_receive_their_own_orders(): void
    {
        Cache::flush();
        [, , $domain] = $this->actingAsTenantRole('owner');
        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $variant = $this->createVariant(price: 125, stock: 10);
        $firstCart = $this->createCart($variant, quantity: 1, sessionId: 'guest-session-first');
        $secondCart = $this->createCart($variant, quantity: 2, sessionId: 'guest-session-second');
        $url = $this->tenantUrl($domain, 'checkout');
        $idempotencyKey = 'shared-guest-checkout-'.fake()->uuid();
        $headers = ['Idempotency-Key' => $idempotencyKey];
        $firstPayload = $this->checkoutPayload($firstCart->session_id);
        $firstPayload['customer_name'] = 'First Guest';
        $firstPayload['customer_phone'] = '0901111111';
        $firstPayload['customer_email'] = 'first-guest@example.test';
        $secondPayload = $this->checkoutPayload($secondCart->session_id);
        $secondPayload['customer_name'] = 'Second Guest';
        $secondPayload['customer_phone'] = '0902222222';
        $secondPayload['customer_email'] = 'second-guest@example.test';

        $this->assertNull(Auth::guard()->user());
        $first = $this->postJson($url, $firstPayload, $headers)->assertCreated();
        $second = $this->postJson($url, $secondPayload, $headers)->assertCreated();

        $this->assertNotSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertNotSame($first->json('data.customer_id'), $second->json('data.customer_id'));
        $this->assertSame('First Guest', $first->json('data.customer_name'));
        $this->assertSame('first-guest@example.test', $first->json('data.customer_email'));
        $this->assertSame('Second Guest', $second->json('data.customer_name'));
        $this->assertSame('second-guest@example.test', $second->json('data.customer_email'));
        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(2, Order::count());
        $this->assertDatabaseMissing('carts', ['id' => $firstCart->id]);
        $this->assertDatabaseMissing('carts', ['id' => $secondCart->id]);
    }

    public function test_logged_in_customer_checkout_order_is_listed_and_openable_regardless_of_contact_details(): void
    {
        Mail::fake();
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$account, $customer] = $this->createCustomerAccountFixture('order-owner@example.test');
        $token = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $variant = $this->createVariant(price: 100, stock: 5);
        $cart = $this->createCart($variant, quantity: 2, sessionId: 'customer-owned-cart-session');

        $payload = array_merge($this->checkoutPayload($cart->session_id), [
            'customer_name' => 'Liên Hệ Khác',
            'customer_phone' => '0909999888',
            'customer_email' => 'lien-he-khac@example.test',
        ]);

        Auth::forgetGuards();
        $orderNumber = $this->withToken($token)
            ->postJson($this->tenantUrl($domain, 'checkout'), $payload, ['Idempotency-Key' => 'signed-in-checkout'])
            ->assertCreated()
            ->json('data.order_number');

        $this->assertNotNull($orderNumber);
        $this->assertDatabaseHas('orders', [
            'order_number' => $orderNumber,
            'customer_id' => $customer->id,
        ]);

        Auth::forgetGuards();
        $this->withToken($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk()
            ->assertJsonFragment(['order_number' => $orderNumber]);

        Auth::forgetGuards();
        $this->withToken($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders/'.$orderNumber))
            ->assertOk()
            ->assertJsonFragment(['order_number' => $orderNumber]);
    }

    public function test_guest_checkout_matching_customer_contact_stays_hidden_from_history_and_detail(): void
    {
        Mail::fake();
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        [$account, $customer] = $this->createCustomerAccountFixture('hidden-owner@example.test');
        $token = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;

        $variant = $this->createVariant(stock: 5);
        $guestCart = $this->createCart($variant, quantity: 1, sessionId: 'guest-same-contact-session');

        $guestPayload = array_merge($this->checkoutPayload($guestCart->session_id), [
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
        ]);

        Auth::forgetGuards();
        $guestOrderNumber = $this->postJson($this->tenantUrl($domain, 'checkout'), $guestPayload)
            ->assertCreated()
            ->json('data.order_number');

        $this->assertNotNull($guestOrderNumber);
        $guestOrder = Order::where('order_number', $guestOrderNumber)->firstOrFail();
        $this->assertNotSame($customer->id, $guestOrder->customer_id);

        Auth::forgetGuards();
        $this->withToken($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders'))
            ->assertOk()
            ->assertJsonMissing(['order_number' => $guestOrderNumber]);

        Auth::forgetGuards();
        $this->withToken($token)
            ->getJson($this->tenantUrl($domain, 'customer/orders/'.$guestOrderNumber))
            ->assertNotFound();
    }

    public function test_customer_token_from_another_tenant_is_forbidden_and_creates_no_order(): void
    {
        Mail::fake();
        [$tenant] = $this->actingAsTenantRole('owner');
        [$account] = $this->createCustomerAccountFixture('cross-tenant@example.test');
        $token = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $variant = $this->createVariant(stock: 5);
        $cart = $this->createCart($variant, quantity: 1, sessionId: 'cross-tenant-cart-session');

        [, , $otherDomain] = $this->actingAsTenantRole('owner');

        Auth::forgetGuards();
        $this->withToken($token)
            ->postJson($this->tenantUrl($otherDomain, 'checkout'), $this->checkoutPayload($cart->session_id))
            ->assertForbidden();

        $this->assertSame(0, Order::count());
    }

    private function createCustomerAccountFixture(string $email): array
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

    private function createVariant(float $price = 100, int $stock = 5): ProductVariant
    {
        $product = Product::create([
            'name' => 'Checkout test product',
            'slug' => 'checkout-test-'.fake()->unique()->numerify('######'),
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.fake()->unique()->numerify('######'),
            'price' => $price,
            'stock_quantity' => $stock,
        ]);
    }

    private function createCart(ProductVariant $variant, int $quantity, string $sessionId): Cart
    {
        $cart = Cart::create(['session_id' => $sessionId]);
        $cart->items()->create([
            'variant_id' => $variant->id,
            'quantity' => $quantity,
        ]);

        return $cart;
    }

    private function checkoutPayload(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => 'checkout@example.test',
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'Ho Chi Minh City'],
            'payment_method' => 'cod',
        ];
    }
}
