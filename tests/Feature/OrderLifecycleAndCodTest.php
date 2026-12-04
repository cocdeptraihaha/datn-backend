<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TenantApiTestCase;

/**
 * Order lifecycle matrix, COD evidence separation, and dashboard measures.
 *
 * These lock in the P2 rules: impossible transitions are refused, cancelling
 * after dispatch cannot inflate stock, COD collection and remittance are
 * separate audited events, and "real receipt" excludes sandbox money.
 */
class OrderLifecycleAndCodTest extends TenantApiTestCase
{
    public function test_only_matrix_transitions_are_accepted_and_timestamps_are_stamped(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-1');

        // open -> completed is not allowed (must confirm first).
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'completed'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_status_transition');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])->assertOk();
        $confirmedAt = $order->fresh()->confirmed_at;
        $this->assertNotNull($confirmedAt);

        // Re-confirming is a no-op: the timestamp must not move.
        $this->travel(2)->minutes();
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])->assertOk();
        $this->assertSame($confirmedAt->toIso8601String(), $order->fresh()->confirmed_at->toIso8601String());
    }

    public function test_completion_requires_delivery_and_delivered_at_is_set_on_handover(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-2', status: 'confirmed');
        $this->stubItems($order);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'completed'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'completion_requires_delivery');

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();
        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'delivered'])->assertOk();

        $this->assertNotNull($order->fresh()->delivered_at);
    }

    public function test_cancel_after_dispatch_is_refused_so_stock_is_not_inflated(): void
    {
        $this->actingAsTenantRole('owner');
        $location = Location::create([
            'name' => 'Kho', 'code' => 'K-'.uniqid(), 'is_default' => true, 'is_active' => true, 'is_fulfillment' => true,
        ]);
        $variant = $this->makeVariant(3);
        $order = $this->makeOrder('ORD-LC-3', status: 'confirmed');
        $this->stubItems($order, $variant->id);

        $this->postJson($this->adminUrl('admin/inventory/adjust'), [
            'location_id' => $location->id, 'variant_id' => $variant->id, 'qty' => 3, 'type' => 'on_hand',
        ])->assertOk();

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])->assertOk();

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cancel_after_dispatch');

        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_one_put_cannot_combine_cancel_and_dispatch(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-LC-4', status: 'confirmed');
        $this->stubItems($order);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), [
            'status' => 'cancelled',
            'fulfillment_status' => 'fulfilled',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_combined_transition');

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame('unfulfilled', $order->fresh()->fulfillment_status);
    }

    public function test_cod_collection_and_remittance_are_separate_audited_events(): void
    {
        [$tenant, $user] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-COD-1', paymentMethod: 'cod', grandTotal: '199000.00');

        // Remittance before collection is refused.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_collected_yet');

        // Collection records evidence but does NOT mark paid.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [
            'reference' => 'COURIER-1',
        ])->assertOk()->assertJsonPath('data.financial_status', 'pending');

        $collected = $order->fresh();
        $this->assertSame(199000, (int) $collected->cod_collected_dong);
        $this->assertNull($collected->cod_remitted_at);

        // A second collection is refused.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_collected');

        // Remittance with the wrong amount is refused and never marks paid.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), ['amount_dong' => 1000])
            ->assertStatus(422)
            ->assertJsonPath('code', 'remittance_mismatch');
        $this->assertSame('pending', $order->fresh()->financial_status);

        // Full remittance marks paid and appends the second event.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), [
            'reference' => 'BANK-1',
        ])->assertOk()->assertJsonPath('data.financial_status', 'paid');

        $this->assertSame(2, PaymentEvent::where('order_id', $order->id)->count());
        $this->assertSame(199000, (int) $order->fresh()->cod_remitted_dong);
    }

    public function test_cod_amount_defaults_to_the_canonical_order_total(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-COD-2', paymentMethod: 'cod', grandTotal: '150000.50');

        // Stored fraction is preserved honestly; collection defaults to it.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [])->assertOk();

        $this->assertSame(150001, (int) $order->fresh()->cod_collected_dong);
        $this->assertSame('150000.50', (string) $order->fresh()->grand_total);
    }

    public function test_partial_collection_is_recorded_honestly_and_remittance_must_match_it(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-COD-3', paymentMethod: 'cod', grandTotal: '200000.00');

        // The courier only collected part of the amount: it is stored as-is and
        // the order is NOT marked paid.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [
            'amount_dong' => 150000,
            'reference' => 'COURIER-PARTIAL',
        ])->assertOk()->assertJsonPath('data.financial_status', 'pending');

        $this->assertSame(150000, (int) $order->fresh()->cod_collected_dong);

        // Remittance must match what was actually collected, not the order total.
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), [
            'amount_dong' => 200000,
        ])->assertStatus(422)->assertJsonPath('code', 'remittance_mismatch');

        $this->assertSame('pending', $order->fresh()->financial_status);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/remittance'), [
            'amount_dong' => 150000,
        ])->assertOk()->assertJsonPath('data.financial_status', 'paid');
    }

    public function test_dashboard_separates_real_receipt_from_sandbox_and_reports_pending_cod(): void
    {
        $this->actingAsTenantRole('owner');
        $now = now();

        $remitted = $this->makeOrder('ORD-DASH-COD', paymentMethod: 'cod', grandTotal: '100000.00');
        $remitted->update([
            'cod_collected_at' => $now,
            'cod_collected_dong' => 100000,
            'cod_remitted_at' => $now,
            'cod_remitted_dong' => 100000,
            'financial_status' => 'paid',
        ]);

        $pending = $this->makeOrder('ORD-DASH-PEND', paymentMethod: 'cod', grandTotal: '250000.00');
        $pending->update(['cod_collected_at' => $now, 'cod_collected_dong' => 250000]);

        // A simulated Bank Hub IPN must not count as real money.
        PaymentEvent::create([
            'order_id' => $remitted->id,
            'event_type' => PaymentEvent::BANK_IPN_MATCHED,
            'actor_type' => 'system',
            'amount_dong' => 500000,
            'is_sandbox' => true,
            'evidence_type' => 'bank_ipn',
            'evidence_reference' => 'SIM-1',
            'occurred_at' => $now,
        ]);

        $measures = $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->json('measures');

        $this->assertSame(100000, $measures['cod_remitted_dong']);
        $this->assertSame(0, $measures['bank_received_dong']);
        $this->assertSame(500000, $measures['sandbox_received_dong']);
        $this->assertSame(100000, $measures['real_receipt_dong']);
        $this->assertSame(250000, $measures['cod_pending_remittance_dong']);
        $this->assertTrue($measures['sandbox_excluded_from_real']);
    }

    public function test_dashboard_invalidates_its_cache_after_a_cod_collection(): void
    {
        // Uses the database cache (the real default), not just the array driver.
        config(['cache.default' => 'database']);
        Schema::hasTable('cache')
            || $this->artisan('cache:table');
        $this->artisan('migrate');

        [$tenant] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-DASH-CACHE', paymentMethod: 'cod', grandTotal: '199000.00');

        DB::table('cache')->delete();

        $before = $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->json('measures');
        $this->assertSame(0, $before['cod_pending_remittance_dong']);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/cod/collection'), [])->assertOk();

        $after = $this->getJson($this->adminUrl('admin/dashboard'))->assertOk()->json('measures');
        $this->assertSame(199000, $after['cod_pending_remittance_dong']);
    }

    private function makeOrder(
        string $number,
        string $status = 'open',
        string $paymentMethod = 'cod',
        string $grandTotal = '100000.00',
    ): Order {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => $status,
            'payment_method' => $paymentMethod,
            'grand_total' => $grandTotal,
            'subtotal' => $grandTotal,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }

    private function stubItems(Order $order, ?int $variantId = null): void
    {
        $order->items()->create([
            'variant_id' => $variantId,
            'product_name' => 'Áo',
            'sku' => 'SKU-'.uniqid(),
            'price' => '100000.00',
            'quantity' => 1,
            'total' => '100000.00',
        ]);
    }

    private function makeVariant(int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Lifecycle '.uniqid(),
            'slug' => 'lc-'.uniqid(),
            'base_price' => '100000.00',
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LC-'.uniqid(),
            'price' => '100000.00',
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }
}
