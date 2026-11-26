<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\Cart;
use App\Models\CartItem;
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
            ->assertJsonPath('order.payment_method', 'cod')
            ->assertJsonPath('order.subtotal', '350.00')
            ->assertJsonPath('order.grand_total', '350.00')
            ->assertJsonPath('order.items.0.price', '175.00')
            ->assertJsonPath('order.items.0.total', '350.00');

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart->id]);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
        Mail::assertQueued(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($response) {
            return $mail->order->order_number === $response->json('order.order_number');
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

        $this->assertSame($first->json('order.order_number'), $second->json('order.order_number'));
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

        $this->assertNotSame($first->json('order.order_number'), $second->json('order.order_number'));
        $this->assertNotSame($first->json('order.customer_id'), $second->json('order.customer_id'));
        $this->assertSame('First Guest', $first->json('order.customer_name'));
        $this->assertSame('first-guest@example.test', $first->json('order.customer_email'));
        $this->assertSame('Second Guest', $second->json('order.customer_name'));
        $this->assertSame('second-guest@example.test', $second->json('order.customer_email'));
        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(2, Order::count());
        $this->assertDatabaseMissing('carts', ['id' => $firstCart->id]);
        $this->assertDatabaseMissing('carts', ['id' => $secondCart->id]);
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
