<?php

namespace Tests\Feature\Contract;

use App\Models\Location;
use App\Models\Order;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class OrderContractTest extends TenantApiTestCase
{
    use AssertsJsonShape, CreatesOrderFixtures;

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
        $variant = $this->makeCheckoutVariant(stock: 10);
        $sessionId = $this->makeCheckoutCart($variant, 2, prefix: 'order-session');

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
        $this->assertArrayHasKey('payment_url', $response->json('meta'));
        $response->assertJsonPath('meta.payment_url', null);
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
            'customer_email' => 'khach@example.test',
            'shipping_address' => ['address' => '1 Trần Phú'],
            'payment_method' => 'cod',
        ])->assertStatus(422)->assertJsonPath('message', 'Giỏ hàng trống hoặc không tồn tại');
    }

    public function test_insufficient_stock_keeps_the_errors_cart_payload(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant(stock: 1);
        $sessionId = $this->makeCheckoutCart($variant, 5, prefix: 'order-session');

        $response = $this->postJson($this->tenantUrl($domain, 'checkout'), [
            'session_id' => $sessionId,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'customer_email' => 'khach@example.test',
            'shipping_address' => ['address' => '1 Trần Phú'],
            'payment_method' => 'cod',
        ])->assertStatus(422);

        $this->assertStringContainsString('không đủ tồn kho', $response->json('message'));
        $this->assertIsArray($response->json('errors.cart'));
    }

    public function test_checkout_requires_a_valid_email(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeCheckoutVariant(stock: 5);
        $sessionId = $this->makeCheckoutCart($variant, 1, prefix: 'email-session');

        foreach ([[], 'not-an-email'] as $email) {
            $payload = $this->makeCheckoutPayload($sessionId);
            if ($email === []) {
                unset($payload['customer_email']);
            } else {
                $payload['customer_email'] = $email;
            }

            $this->postJson($this->tenantUrl($domain, 'checkout'), $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer_email']);
        }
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

    public function test_legacy_vnpay_order_remains_readable_without_exposing_verification_fields(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LEGACY-VNPAY', [
            'payment_method' => 'vnpay',
            'financial_status' => 'paid',
        ]);
        $order->forceFill([
            'vnpay_transaction_id' => 'VN-LEGACY-1',
            'vnpay_response_code' => '00',
            'vnpay_paid_at' => now(),
        ])->save();

        $order = $order->fresh();
        $this->assertSame('VN-LEGACY-1', $order->vnpay_transaction_id);
        $this->assertSame('00', $order->vnpay_response_code);
        $this->assertNotNull($order->vnpay_paid_at);

        $detail = $this->getJson($this->adminUrl('admin/orders/'.$order->id))
            ->assertOk()
            ->assertJsonPath('data.payment_method', 'vnpay');
        $this->assertArrayNotHasKey('vnpay_transaction_id', $detail->json('data'));
        $this->assertArrayNotHasKey('vnpay_response_code', $detail->json('data'));
        $this->assertArrayNotHasKey('vnpay_paid_at', $detail->json('data'));

        $this->getJson($this->tenantUrl($domain, 'orders/ORD-LEGACY-VNPAY'))
            ->assertOk()
            ->assertJsonPath('data.payment_method', 'vnpay');

        $invoiceId = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])
            ->assertCreated()
            ->json('data.id');
        $html = $this->get($this->adminUrl('admin/invoices/'.$invoiceId.'/print?format=A4'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('VNPAY', $html);
        $this->assertStringNotContainsString('Thanh toán khi nhận hàng (COD)', $html);
        $this->assertStringNotContainsString('Chuyển khoản ngân hàng', $html);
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
        $variant = $this->makeCheckoutVariant(stock: 5);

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
}
