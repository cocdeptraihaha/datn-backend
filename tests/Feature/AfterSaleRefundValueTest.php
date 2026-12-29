<?php

namespace Tests\Feature;

use App\Models\AfterSaleRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Support\Money;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TenantApiTestCase;

class AfterSaleRefundValueTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_fully_discounted_line_cannot_claim_money_paid_for_another_line(): void
    {
        [$domain, $token, $order] = $this->paidOrder(100000, 200000, 100000);
        $free = $this->line($order, 100000, 1, 100000, 100000, 0);
        $this->line($order, 100000, 1, 100000, 0, 100000);

        // A zero net with a real recorded discount is not a missing snapshot.
        $this->assertSame(0, $free->fresh()->line_net_dong);
        $this->assertSame(100000, $free->fresh()->discount_dong);
        $this->requestRefund($domain, $token, $order, $free, 'computed')
            ->assertUnprocessable()->assertJsonPath('code', 'no_refundable_amount');
        $this->requestRefund($domain, $token, $order, $free, 'custom', 1)
            ->assertUnprocessable()->assertJsonPath('code', 'no_refundable_amount');

        $this->assertSame(0, AfterSaleRequest::query()->count());
        $this->assertSame(0, OrderRefund::query()->count());
        $this->assertSame(0, PaymentEvent::where('order_id', $order->id)->count());
        Http::assertNothingSent();
    }

    public function test_legacy_gross_fallback_and_partial_discount_preserve_refundable_values(): void
    {
        [$domain, $token, $order] = $this->paidOrder(170000, 200000, 30000);
        // Prior to discount migration, the new columns take zero defaults.
        $legacy = $this->line($order, 100000, 1, 100000);
        $partial = $this->line($order, 50000, 2, 100000, 30000, 70000);

        $this->assertSame(0, $legacy->fresh()->line_net_dong);
        $this->assertSame(0, $legacy->fresh()->discount_dong);
        $this->requestRefund($domain, $token, $order, $partial, 'custom', 35001)
            ->assertUnprocessable()->assertJsonPath('code', 'refund_amount_exceeds_selected_value');
        $this->requestRefund($domain, $token, $order, $partial, 'computed')
            ->assertCreated()->assertJsonPath('data.requested_amount_dong', 35000);
        $this->requestRefund($domain, $token, $order, $legacy, 'computed')
            ->assertCreated()->assertJsonPath('data.requested_amount_dong', 100000);

        $this->assertSame(2, AfterSaleRequest::query()->count());
        $this->assertSame(0, OrderRefund::query()->count());
        $this->assertSame(135000, (int) PaymentEvent::where('order_id', $order->id)
            ->where('event_type', 'refund_requested')->sum('amount_dong'));
        Http::assertNothingSent();
    }

    public function test_zero_persisted_gross_never_recovers_money_from_unit_price(): void
    {
        [$domain, $token, $order] = $this->paidOrder(100000, 100000, 0);
        $zero = $this->line($order, 100000, 1, 0, 0, 0);
        $this->line($order, 100000, 1, 100000, 0, 100000);

        $this->requestRefund($domain, $token, $order, $zero, 'computed')
            ->assertUnprocessable()->assertJsonPath('code', 'no_refundable_amount');
        $this->assertSame(0, AfterSaleRequest::where('order_id', $order->id)->count());
        $this->assertSame(0, OrderRefund::where('order_id', $order->id)->count());
        $this->assertSame(0, PaymentEvent::where('order_id', $order->id)->count());
        Http::assertNothingSent();
    }

    /** @return array{string,string,Order} */
    private function paidOrder(int $paid, int $subtotal, int $discount): array
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        [$account, $customer] = $this->createCustomerAccountFixture('refund-value@example.test');
        $token = $account->createToken('customer-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $order = Order::create([
            'order_number' => 'ORD-VALUE-'.Str::random(6),
            'customer_id' => $customer->id,
            'customer_name' => 'Refund value tester',
            'customer_phone' => '0900000001',
            'customer_email' => $account->email,
            'status' => 'completed',
            'financial_status' => 'paid',
            'fulfillment_status' => 'delivered',
            'payment_method' => 'cod',
            'subtotal' => Money::toDecimal($subtotal),
            'discount_total' => Money::toDecimal($discount),
            'shipping_total' => '0.00',
            'grand_total' => Money::toDecimal($paid),
            'shipping_address' => ['street' => 'Test street', 'city' => 'HCM'],
            'delivered_at' => now()->subDay(),
            'confirmed_at' => now()->subDays(3),
            'cod_collected_at' => now()->subHours(2),
            'cod_collected_dong' => $paid,
            'cod_remitted_at' => now()->subHour(),
            'cod_remitted_dong' => $paid,
        ]);

        return [$domain, $token, $order];
    }

    private function line(Order $order, int $price, int $quantity, int $gross, ?int $discount = null, ?int $net = null): OrderItem
    {
        $variant = $this->makeCheckoutVariant(Money::toDecimal($price), 10);
        $data = [
            'variant_id' => $variant->id,
            'product_name' => 'Refund value test line',
            'sku' => $variant->sku,
            'price' => Money::toDecimal($price),
            'quantity' => $quantity,
            'total' => Money::toDecimal($gross),
        ];
        if ($discount !== null) {
            $data['discount_dong'] = $discount;
        }
        if ($net !== null) {
            $data['line_net_dong'] = $net;
        }

        return $order->items()->create($data);
    }

    private function requestRefund(string $domain, string $token, Order $order, OrderItem $item, string $mode, ?int $amount = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($this->tenantUrl($domain, "customer/orders/{$order->order_number}/after-sales"), [
            'type' => 'refund_only',
            'reason_code' => 'defective',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'amount_mode' => $mode,
            'custom_amount_dong' => $amount,
            'bank_name' => 'Test Bank',
            'bank_account_number' => '9876543210',
            'bank_account_holder' => 'TEST ACCOUNT',
            'confirmed_responsibility' => true,
            'idempotency_key' => (string) Str::uuid(),
        ], ['Authorization' => 'Bearer '.$token]);
    }
}
