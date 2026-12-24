<?php

namespace Tests\Feature;

use App\Models\Fulfillment;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class OrderFulfillmentTest extends TenantApiTestCase
{
    use CreatesOrderFixtures;

    public function test_staff_checkout_confirm_dispatch_and_delivery_records_one_fulfillment_and_keeps_control_order_unchanged(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');

        $variantA = $this->makeCheckoutVariant(stock: 10);
        $sessionA = $this->makeCheckoutCart($variantA, 1, prefix: 'f17-a');
        $orderA = $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionA, [
            'customer_name' => 'Order A',
        ]))->assertCreated()->json('data.id');

        $variantB = $this->makeCheckoutVariant(stock: 10);
        $sessionB = $this->makeCheckoutCart($variantB, 1, prefix: 'f17-b');
        $orderB = $this->postJson($this->tenantUrl($domain, 'checkout'), $this->makeCheckoutPayload($sessionB, [
            'customer_name' => 'Control B',
        ]))->assertCreated()->json('data.id');

        $this->assertNotSame($orderA, $orderB);

        $bBefore = $this->getJson($this->adminUrl('admin/orders/'.$orderB))->assertOk()->json('data');
        $statusUrl = $this->adminUrl('admin/orders/'.$orderA.'/status');

        $this->putJson($statusUrl, ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'unfulfilled');

        $this->getJson($this->adminUrl('admin/orders/'.$orderA))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'unfulfilled');

        $this->putJson($statusUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $this->getJson($this->adminUrl('admin/orders/'.$orderA))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $list = $this->getJson($this->adminUrl('admin/fulfillments'))->assertOk();
        $list->assertJsonPath('meta.total', 1);
        $list->assertJsonPath('data.0.order_id', $orderA);
        $list->assertJsonPath('data.0.status', 'shipped');
        $list->assertJsonPath('data.0.tracking_number', null);
        $list->assertJsonPath('data.0.shipping_provider', null);

        $fulfillmentId = $list->json('data.0.id');

        $this->putJson($this->adminUrl('admin/fulfillments/'.$fulfillmentId.'/status'), [
            'status' => 'shipped',
            'tracking_number' => 'TRACK-A',
            'shipping_provider' => 'GHN',
        ])->assertOk()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.tracking_number', 'TRACK-A')
            ->assertJsonPath('data.shipping_provider', 'GHN');

        $this->putJson($statusUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $this->assertSame(1, Fulfillment::query()->where('order_id', $orderA)->count());

        $this->putJson($statusUrl, ['fulfillment_status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'delivered');

        $this->putJson($statusUrl, ['fulfillment_status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'delivered');

        $orderARead = $this->getJson($this->adminUrl('admin/orders/'.$orderA))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'delivered');
        $this->assertNotNull($orderARead->json('data.lifecycle.delivered_at'));

        $this->getJson($this->adminUrl('admin/fulfillments/'.$fulfillmentId))
            ->assertOk()
            ->assertJsonPath('data.id', $fulfillmentId)
            ->assertJsonPath('data.order_id', $orderA)
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.tracking_number', 'TRACK-A')
            ->assertJsonPath('data.shipping_provider', 'GHN');

        $this->assertSame(1, Fulfillment::query()->where('order_id', $orderA)->count());
        $this->getJson($this->adminUrl('admin/fulfillments'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $bAfter = $this->getJson($this->adminUrl('admin/orders/'.$orderB))->assertOk()->json('data');

        foreach (['id', 'status', 'financial_status', 'fulfillment_status', 'grand_total', 'updated_at'] as $key) {
            $this->assertSame($bBefore[$key], $bAfter[$key], "Control order field {$key} changed.");
        }

        $this->assertSame('unfulfilled', $bAfter['fulfillment_status']);
        $this->assertSame(0, Fulfillment::query()->where('order_id', $orderB)->count());
    }

    public function test_dispatch_reuses_pending_fulfillment_and_delivery_preserves_tracking(): void
    {
        $this->actingAsTenantRole('staff');
        $order = $this->makeOrder('ORD-F17-REUSE', ['status' => 'confirmed']);
        $existing = Fulfillment::create([
            'order_id' => $order->id,
            'status' => 'pending',
            'tracking_number' => 'TRACK-OLD',
            'shipping_provider' => 'GHN',
        ]);
        $statusUrl = $this->adminUrl('admin/orders/'.$order->id.'/status');

        $this->putJson($statusUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $this->assertSame(1, Fulfillment::query()->where('order_id', $order->id)->count());
        $shipped = $existing->fresh();
        $this->assertSame('shipped', $shipped->status);
        $this->assertSame('TRACK-OLD', $shipped->tracking_number);
        $this->assertSame('GHN', $shipped->shipping_provider);

        $this->putJson($statusUrl, ['fulfillment_status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'delivered');

        $this->assertSame(1, Fulfillment::query()->where('order_id', $order->id)->count());
        $delivered = $existing->fresh();
        $this->assertSame('delivered', $delivered->status);
        $this->assertSame('TRACK-OLD', $delivered->tracking_number);
        $this->assertSame('GHN', $delivered->shipping_provider);
    }

    public function test_ineligible_fulfillment_transitions_leave_orders_and_fulfillments_unchanged(): void
    {
        $this->actingAsTenantRole('staff');

        $open = $this->makeOrder('ORD-F17-OPEN');
        $openUrl = $this->adminUrl('admin/orders/'.$open->id.'/status');

        $this->putJson($openUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'fulfillment_requires_confirmation');
        $this->assertSame(0, Fulfillment::query()->where('order_id', $open->id)->count());
        $this->getJson($this->adminUrl('admin/orders/'.$open->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.fulfillment_status', 'unfulfilled');

        $this->putJson($openUrl, ['status' => 'confirmed'])->assertOk();

        $this->putJson($openUrl, ['fulfillment_status' => 'delivered'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_fulfillment_transition');
        $this->assertSame(0, Fulfillment::query()->where('order_id', $open->id)->count());
        $this->getJson($this->adminUrl('admin/orders/'.$open->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'unfulfilled');

        $banking = $this->makeOrder('ORD-F17-BANK', [
            'status' => 'confirmed',
            'payment_method' => 'banking',
            'financial_status' => 'pending',
        ]);
        $bankingUrl = $this->adminUrl('admin/orders/'.$banking->id.'/status');

        $this->putJson($bankingUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'dispatch_before_payment');
        $this->assertSame(0, Fulfillment::query()->where('order_id', $banking->id)->count());
        $this->getJson($this->adminUrl('admin/orders/'.$banking->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'unfulfilled');

        $paidBanking = $this->makeOrder('ORD-F17-BANK-PAID', [
            'status' => 'confirmed',
            'payment_method' => 'banking',
            'financial_status' => 'paid',
        ]);
        $paidBankingUrl = $this->adminUrl('admin/orders/'.$paidBanking->id.'/status');

        $this->putJson($paidBankingUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');
        $this->assertSame(1, Fulfillment::query()->where('order_id', $paidBanking->id)->count());
        $this->getJson($this->adminUrl('admin/orders/'.$paidBanking->id))
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $this->putJson($openUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');
        $this->assertSame(1, Fulfillment::query()->where('order_id', $open->id)->count());

        $this->putJson($openUrl, ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');
        $this->assertSame(1, Fulfillment::query()->where('order_id', $open->id)->count());

        $this->putJson($openUrl, ['status' => 'cancelled'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'cancel_after_dispatch');
        $this->getJson($this->adminUrl('admin/orders/'.$open->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');
        $this->assertSame(
            'shipped',
            Fulfillment::query()->where('order_id', $open->id)->sole()->status,
        );
    }
}
