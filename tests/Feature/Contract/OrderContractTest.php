<?php

namespace Tests\Feature\Contract;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class OrderContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const ORDER_KEYS = [
        'id', 'order_number', 'customer_id', 'customer_name', 'customer_phone',
        'customer_email', 'status', 'financial_status', 'fulfillment_status',
        'payment_method', 'subtotal', 'discount_total', 'shipping_total',
        'grand_total', 'shipping_address', 'notes', 'created_at', 'updated_at',
        'items',
    ];

    private const NOTIFICATION_KEYS = [
        'id', 'order_number', 'customer_name', 'created_at', 'grand_total', 'read_at', 'is_unread',
    ];

    public function test_checkout_returns_the_order_in_data_and_the_payment_url_in_meta(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);
        $sessionId = $this->makeCart($variant, 2);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout'), [
            'session_id' => $sessionId,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'customer_email' => 'khach@example.test',
            'shipping_address' => ['address' => '1 Trần Phú', 'city' => 'Hà Nội'],
            'payment_method' => 'cod',
        ])->assertCreated();

        $response->assertJsonPath('message', 'Đặt hàng thành công!');
        $this->assertJsonKeys($response, self::ORDER_KEYS);
        // COD không sinh payment_url; meta phải có key đó với giá trị null.
        $this->assertArrayHasKey('payment_url', $response->json('meta'));
        $response->assertJsonPath('meta.payment_url', null);
        // Tiền là chuỗi decimal:2.
        $response->assertJsonPath('data.subtotal', '200000.00');
        $response->assertJsonPath('data.grand_total', '200000.00');

        $this->getJson($this->adminUrl('admin/order-notifications'))
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.id', $response->json('data.id'))
            ->assertJsonPath('data.0.customer_name', 'Khách')
            ->assertJsonPath('data.0.is_unread', true);
    }

    public function test_empty_cart_keeps_its_422_message_body(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $this->postJson($this->tenantUrl($domain, 'checkout'), [
            'session_id' => 'missing-session',
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'shipping_address' => ['address' => '1 Trần Phú'],
            'payment_method' => 'cod',
        ])->assertStatus(422)->assertJsonPath('message', 'Giỏ hàng trống hoặc không tồn tại');
    }

    public function test_insufficient_stock_keeps_the_errors_cart_payload(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 1);
        $sessionId = $this->makeCart($variant, 5);

        $response = $this->postJson($this->tenantUrl($domain, 'checkout'), [
            'session_id' => $sessionId,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'shipping_address' => ['address' => '1 Trần Phú'],
            'payment_method' => 'cod',
        ])->assertStatus(422);

        $this->assertStringContainsString('không đủ tồn kho', $response->json('message'));
        // 422 tự dựng: phải có errors.cart, không đổi sang ValidationException.
        $this->assertIsArray($response->json('errors.cart'));
    }

    public function test_public_order_lookup_puts_the_tenant_in_meta(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-PUB-1');

        $response = $this->getJson($this->tenantUrl($domain, 'orders/ORD-PUB-1'))->assertOk();

        $this->assertEnvelope($response, ['tenant']);
        $response->assertJsonPath('data.order_number', 'ORD-PUB-1');
    }

    public function test_admin_index_paginates_and_puts_status_counts_in_meta(): void
    {
        $this->actingAsTenantRole('owner');
        $this->makeOrder('ORD-ADM-1');
        $this->makeOrder('ORD-ADM-2', 'cancelled');

        $response = $this->getJson($this->adminUrl('admin/orders'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'status_counts']);
        $response->assertJsonPath('meta.total', 2);
        // status_counts là số liệu toàn cửa hàng, không bị lọc theo query.
        $response->assertJsonPath('meta.status_counts.all', 2);
        $response->assertJsonPath('meta.status_counts.cancelled', 1);
        $this->assertArrayHasKey('uses_bank_hub', $response->json('data.0'));
    }

    public function test_admin_show_returns_the_order_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-ADM-3');

        $this->getJson($this->adminUrl('admin/orders/'.$order->id))
            ->assertOk()
            ->assertJsonPath('data.order_number', 'ORD-ADM-3')
            ->assertJsonPath('data.uses_bank_hub', false);
    }

    public function test_order_notifications_paginate_and_keep_read_state_per_account(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $this->makeOrder('ORD-NOTICE-1');
        $latest = $this->makeOrder('ORD-NOTICE-2');
        $list = $this->adminUrl('admin/order-notifications');
        $detail = $list.'/'.$latest->id;

        $response = $this->getJson($list.'?per_page=1')->assertOk()
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.is_unread', true);
        $this->assertJsonListKeys($response, self::NOTIFICATION_KEYS);

        $this->freezeTime(function () use ($detail): void {
            $this->putJson($detail.'/read')->assertNoContent();
        });
        $firstRead = $this->getJson($detail)->assertOk()->json('data.read_at');
        $this->assertIsString($firstRead);
        $this->travel(1)->minute();
        $this->putJson($detail.'/read')->assertNoContent();
        $this->travelBack();
        $this->getJson($detail)->assertOk()->assertJsonPath('data.read_at', $firstRead);
        $this->getJson($list.'?per_page=1&page=2')->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.order_number', 'ORD-NOTICE-1');

        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view']]);
        Sanctum::actingAs($staff);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.read_at', null)->assertJsonPath('data.is_unread', true);
        $this->getJson($list)->assertOk()->assertJsonPath('meta.unread_count', 2);
        $this->putJson($list.'/999999/read')->assertNotFound();
        $this->getJson($list.'?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_notification_routes_require_order_permission_and_tenant_membership(): void
    {
        [$tenant, $staff] = $this->actingAsTenantRole('staff');
        $order = $this->makeOrder('ORD-NOTICE-PROTECTED');
        UserTenant::query()->where('user_id', $staff->id)->where('tenant_id', $tenant->id)->update(['permissions' => '[]']);
        $list = $this->adminUrl('admin/order-notifications');
        $this->getJson($list)->assertForbidden();
        $this->getJson($list.'/'.$order->id)->assertForbidden();
        $this->putJson($list.'/'.$order->id.'/read')->assertForbidden();

        $this->actingAsTenantRole('owner');
        $this->withHeader('X-Tenant-Id', $tenant->id)->getJson($list)->assertForbidden();
    }

    public function test_notifications_retain_history_but_only_orders_after_cutoff_are_unread(): void
    {
        $this->actingAsTenantRole('owner');
        $history = $this->makeOrder('ORD-CUT-HISTORY');
        $this->setNotificationCutoff((int) $history->id);
        $current = $this->makeOrder('ORD-CUT-CURRENT');

        $list = $this->adminUrl('admin/order-notifications');

        $response = $this->getJson($list)->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $current->id)
            ->assertJsonPath('data.0.is_unread', true)
            ->assertJsonPath('data.1.id', $history->id)
            ->assertJsonPath('data.1.is_unread', false);

        $this->getJson($list.'/'.$history->id)->assertOk()
            ->assertJsonPath('data.is_unread', false)
            ->assertJsonPath('data.read_at', null);

        // Pre-cutoff reads are no-ops: no row is persisted and the order stays historical.
        $this->putJson($list.'/'.$history->id.'/read')->assertNoContent();
        $this->assertDatabaseMissing('order_notification_reads', [
            'order_id' => $history->id,
        ]);
        $this->getJson($list)->assertOk()->assertJsonPath('meta.unread_count', 1);
        $this->getJson($list.'/'.$history->id)->assertOk()->assertJsonPath('data.is_unread', false);

        // Post-cutoff reads are idempotent and drop the unread count.
        $this->putJson($list.'/'.$current->id.'/read')->assertNoContent();
        $this->putJson($list.'/'.$current->id.'/read')->assertNoContent();
        $this->assertSame(1, DB::table('order_notification_reads')->where('order_id', $current->id)->count());
        $this->getJson($list)->assertOk()->assertJsonPath('meta.unread_count', 0);
        $this->getJson($list.'/'.$current->id)->assertOk()->assertJsonPath('data.is_unread', false);
    }

    public function test_notification_unread_state_is_scoped_per_account_around_cutoff(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $history = $this->makeOrder('ORD-ISO-HISTORY');
        $this->setNotificationCutoff((int) $history->id);
        $current = $this->makeOrder('ORD-ISO-CURRENT');

        $list = $this->adminUrl('admin/order-notifications');

        $this->putJson($list.'/'.$current->id.'/read')->assertNoContent();
        $this->getJson($list)->assertOk()
            ->assertJsonPath('meta.unread_count', 0)
            ->assertJsonPath('data.0.id', $current->id)
            ->assertJsonPath('data.0.is_unread', false);

        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view']]);
        Sanctum::actingAs($staff);

        $response = $this->getJson($list)->assertOk()
            ->assertJsonPath('meta.unread_count', 1);
        $byId = collect($response->json('data'))->keyBy('id');
        $this->assertFalse($byId[$history->id]['is_unread']);
        $this->assertTrue($byId[$current->id]['is_unread']);

        $this->getJson($list.'/'.$current->id)->assertOk()->assertJsonPath('data.is_unread', true);
        $this->putJson($list.'/'.$current->id.'/read')->assertNoContent();
        $this->assertSame(2, DB::table('order_notification_reads')->where('order_id', $current->id)->count());
    }

    public function test_admin_status_update_returns_the_order_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-ADM-4');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), [
            'status' => 'confirmed',
        ])->assertOk()
            ->assertJsonPath('message', 'Cập nhật trạng thái đơn hàng thành công.')
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_cancelling_restores_stock_once(): void
    {
        $this->actingAsTenantRole('owner');
        Location::create(['name' => 'Kho', 'code' => 'K1', 'is_default' => true]);
        $variant = $this->makeVariant(stock: 5);

        $order = Order::create([
            'order_number' => 'ORD-ADM-5',
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'open',
            'grand_total' => 100000,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
        $order->items()->create([
            'variant_id' => $variant->id,
            'product_name' => 'Áo',
            'sku' => $variant->sku,
            'price' => 100000,
            'quantity' => 3,
            'total' => 300000,
        ]);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled'])->assertOk();
        $this->assertSame(8, $variant->fresh()->stock_quantity);

        // Huỷ lần nữa không được hoàn thêm.
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled'])->assertOk();
        $this->assertSame(8, $variant->fresh()->stock_quantity);
    }

    public function test_status_values_are_constrained(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-ADM-6');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), [
            'status' => 'weird',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_vnpay_callback_stays_flat(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        // Chữ ký sai -> payload protocol phẳng, không bọc data.
        $response = $this->getJson($this->tenantUrl($domain, 'checkout/vnpay-callback'))
            ->assertStatus(400);

        $this->assertArrayHasKey('success', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    private function setNotificationCutoff(int $cutoff): void
    {
        DB::table('order_notification_settings')->update(['cutoff_order_id' => $cutoff]);
    }

    private function makeVariant(int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Áo '.uniqid(),
            'slug' => 'ao-'.uniqid(),
            'base_price' => 100000,
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.uniqid(),
            'price' => 100000,
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeCart(ProductVariant $variant, int $quantity): string
    {
        $sessionId = 'order-session-'.uniqid();
        $cart = Cart::create(['session_id' => $sessionId]);
        CartItem::create([
            'cart_id' => $cart->id,
            'variant_id' => $variant->id,
            'quantity' => $quantity,
        ]);

        return $sessionId;
    }

    private function makeOrder(string $number, string $status = 'open'): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => $status,
            'grand_total' => 100000,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }
}
