<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Services\VNPayService;
use Tests\TestCase;

class TenantVNPayCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_vnpay_service_generates_and_verifies_signature(): void
    {
        config([
            'services.vnpay.tmn_code' => '<redacted-vnpay-tmn>',
            'services.vnpay.hash_secret' => '<redacted-vnpay-secret>',
            'services.vnpay.url' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
            'services.vnpay.return_url' => 'http://localhost:3000/checkout/vnpay-return',
        ]);

        $service = new VNPayService();
        $paymentUrl = $service->createPaymentUrl('ORD-TEST-123', 250000, 'Thanh toan don hang ORD-TEST-123', '127.0.0.1', 'NCB');

        $this->assertStringContainsString('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html', $paymentUrl);
        $this->assertStringContainsString('vnp_TmnCode=<redacted-vnpay-tmn>', $paymentUrl);
        $this->assertStringContainsString('vnp_TxnRef=ORD-TEST-123', $paymentUrl);
        $this->assertStringContainsString('vnp_SecureHash=', $paymentUrl);

        // Test signature verify
        $params = [
            'vnp_Amount' => '25000000',
            'vnp_BankCode' => 'NCB',
            'vnp_CardType' => 'ATM',
            'vnp_OrderInfo' => 'Thanh toan don hang ORD-TEST-123',
            'vnp_PayDate' => '20261012100000',
            'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => '<redacted-vnpay-tmn>',
            'vnp_TransactionNo' => '14000000',
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => 'ORD-TEST-123',
        ];

        // Generate valid hash
        ksort($params);
        $i = 0;
        $hashData = '';
        foreach ($params as $key => $value) {
            if ($i == 1) {
                $hashData .= '&' . urlencode($key) . '=' . urlencode($value);
            } else {
                $hashData .= urlencode($key) . '=' . urlencode($value);
                $i = 1;
            }
        }
        $params['vnp_SecureHash'] = hash_hmac('sha512', $hashData, '<redacted-vnpay-secret>');

        $this->assertTrue($service->verifyResponse($params));

        // Invalid hash test
        $params['vnp_SecureHash'] = 'invalid_hash_string';
        $this->assertFalse($service->verifyResponse($params));
    }

    public function test_checkout_with_vnpay_creates_order_and_returns_payment_url(): void
    {
        $tenantId = 'shop-vnpay-' . uniqid();
        $domain = "{$tenantId}.localhost";

        $tenant = Tenant::create(['id' => $tenantId]);
        $tenant->domains()->create(['domain' => $domain]);

        $tenant->run(function () use ($domain) {
            $cat = Category::create(['name' => 'Fashion', 'slug' => 'fashion']);
            $product = Product::create([
                'category_id' => $cat->id,
                'name' => 'Áo thun VNPAY',
                'slug' => 'ao-thun-vnpay',
                'is_published' => true,
            ]);
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'AT-VNPAY-01',
                'price' => 200000,
                'stock_quantity' => 10,
                'is_active' => true,
            ]);

            $sessionId = 'test-session-vnpay';
            $cart = Cart::create(['session_id' => $sessionId]);
            $cart->items()->create([
                'variant_id' => $variant->id,
                'quantity' => 2,
            ]);
        });

        // Place order with VNPay
        $response = $this->postJson("http://{$domain}/api/checkout", [
            'session_id' => 'test-session-vnpay',
            'customer_name' => 'NGUYEN VAN A',
            'customer_phone' => '0912345678',
            'shipping_address' => [
                'address' => '123 Pho Hue',
                'city' => 'Ha Noi',
            ],
            'payment_method' => 'vnpay',
            'bank_code' => 'NCB',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'order' => ['id', 'order_number', 'grand_total', 'financial_status'],
                'payment_url',
            ]);

        $this->assertNotNull($response->json('payment_url'));
        $this->assertStringContainsString('https://sandbox.vnpayment.vn', $response->json('payment_url'));

        $orderNumber = $response->json('order.order_number');

        $tenant->run(function () use ($orderNumber) {
            $order = Order::where('order_number', $orderNumber)->first();
            $this->assertEquals('pending', $order->financial_status);
        });

        // Test VNPay callback endpoint with valid signature
        $callbackParams = [
            'vnp_Amount' => '40000000',
            'vnp_BankCode' => 'NCB',
            'vnp_CardType' => 'ATM',
            'vnp_OrderInfo' => "Thanh toan don hang {$orderNumber}",
            'vnp_PayDate' => '20261012100000',
            'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => '<redacted-vnpay-tmn>',
            'vnp_TransactionNo' => '14000000',
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => $orderNumber,
        ];

        ksort($callbackParams);
        $i = 0;
        $hashData = '';
        foreach ($callbackParams as $key => $value) {
            if ($i == 1) {
                $hashData .= '&' . urlencode($key) . '=' . urlencode($value);
            } else {
                $hashData .= urlencode($key) . '=' . urlencode($value);
                $i = 1;
            }
        }
        $callbackParams['vnp_SecureHash'] = hash_hmac('sha512', $hashData, '<redacted-vnpay-secret>');

        $callbackResponse = $this->getJson("http://{$domain}/api/checkout/vnpay-callback?" . http_build_query($callbackParams));

        $callbackResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Thanh toán VNPAY thành công',
            ]);

        $tenant->run(function () use ($orderNumber) {
            $order = Order::where('order_number', $orderNumber)->first();
            $this->assertEquals('paid', $order->financial_status);
        });
    }
}
