<?php

namespace Tests\Feature;

use App\Models\Order;
use Tests\TenantApiTestCase;

class LegacyVnpayCallbackTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vnpay.hash_secret' => 'test-vnpay-secret']);
    }

    public function test_success_requires_exact_amount_pending_order_and_rejects_replay_double_spend(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $ok = $this->makeOrder('ORD-VNP-OK', 240000);
        $amountMismatch = $this->makeOrder('ORD-VNP-AMT', 240000);
        $cancelled = $this->makeOrder('ORD-VNP-CANCEL', 240000, 'cancelled');

        $this->postVnpayCallback($domain, $amountMismatch, 'VN-AMT', '23999900')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertDatabaseHas('orders', ['id' => $amountMismatch->id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $amountMismatch->id,
            'source' => 'vnpay',
            'issue' => 'amount_mismatch',
            'transaction_id' => 'VN-AMT',
        ]);

        $this->postVnpayCallback($domain, $cancelled, 'VN-CANCEL', '24000000')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertDatabaseHas('orders', ['id' => $cancelled->id, 'financial_status' => 'pending']);
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $cancelled->id,
            'source' => 'vnpay',
            'issue' => 'order_not_pending',
        ]);

        $this->postVnpayCallback($domain, $ok, 'VN-OK-1', '24000000')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('orders', [
            'id' => $ok->id,
            'financial_status' => 'paid',
            'vnpay_transaction_id' => 'VN-OK-1',
        ]);
        $this->assertNotNull($ok->fresh()->vnpay_paid_at);
        $this->assertDatabaseHas('payment_notices', [
            'order_id' => $ok->id,
            'event' => 'paid',
            'reference' => 'VN-OK-1',
        ]);

        $this->postVnpayCallback($domain, $ok, 'VN-OK-1', '24000000')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('orders', ['id' => $ok->id, 'vnpay_transaction_id' => 'VN-OK-1']);
        $this->assertDatabaseCount('payment_notices', 1);

        $this->postVnpayCallback($domain, $ok, 'VN-OK-2', '24000000')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertDatabaseHas('orders', ['id' => $ok->id, 'vnpay_transaction_id' => 'VN-OK-1']);
        $this->assertDatabaseHas('payment_reconciliations', [
            'order_id' => $ok->id,
            'source' => 'vnpay',
            'issue' => 'duplicate',
            'transaction_id' => 'VN-OK-2',
        ]);
    }

    private function postVnpayCallback(string $domain, Order $order, string $transactionId, string $amountCents)
    {
        $params = $this->signed([
            'vnp_TxnRef' => $order->order_number,
            'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00',
            'vnp_TransactionNo' => $transactionId,
            'vnp_Amount' => $amountCents,
        ]);

        return $this->getJson($this->tenantUrl($domain, 'checkout/vnpay-callback?'.http_build_query($params)));
    }

    private function signed(array $params): array
    {
        ksort($params);
        $hashData = '';
        $i = 0;

        foreach ($params as $key => $value) {
            if ($i === 1) {
                $hashData .= '&'.urlencode($key).'='.urlencode((string) $value);
            } else {
                $hashData .= urlencode($key).'='.urlencode((string) $value);
                $i = 1;
            }
        }

        $params['vnp_SecureHash'] = hash_hmac('sha512', $hashData, 'test-vnpay-secret');

        return $params;
    }

    private function makeOrder(string $number, int $total, string $status = 'open'): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách VNPAY',
            'customer_phone' => '0900000001',
            'status' => $status,
            'payment_method' => 'vnpay',
            'grand_total' => $total,
            'subtotal' => $total,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }
}
