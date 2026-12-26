<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\InventoryLevel;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderServiceRequest;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class MerchantVietQrCancellationTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        config(['services.sepay_bank_hub' => ['enabled' => true, 'simulation_enabled' => true, 'client_id' => 'sandbox-id', 'client_secret' => 'sandbox-secret', 'ipn_key' => 'sandbox-ipn-key']]);
    }

    public function test_ipn_wins_then_cancel_releases_stock_and_creates_exactly_one_pending_refund(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        Subscription::where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->notify($ipn);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $show = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk()
            ->assertJsonPath('data.merchant_cancellation.allowed', true)
            ->assertJsonPath('data.merchant_cancellation.refund_dong', 100000);
        $this->assertContains('cancel', $show->json('data.allowed_actions'));
        $this->cancel($order)->assertOk();
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertReleased($level, $reservation);
        $refund = OrderRefund::query()->sole();
        $this->assertSame(100000, $refund->amount_dong);
        $this->assertSame($order->id, $refund->cancellation_order_id);
        $this->assertSame('pending', $refund->status);
        $this->assertTrue($refund->is_sandbox);
        $this->assertDatabaseHas('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_requested', 'amount_dong' => 100000]);
        $this->assertSame(1, PaymentEvent::where('event_type', 'refund_requested')->count());
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/reject"), ['reason' => 'Not proceeding'])->assertUnprocessable();
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/approve"))->assertOk();
        $this->postJson($this->adminUrl("admin/refunds/{$refund->id}/confirm"), ['reference' => 'REFUND-PROOF', 'proof_note' => 'Verified manual transfer'])->assertOk();
        $this->assertSame('refunded', $order->fresh()->financial_status);
        Http::assertNothingSent();
    }

    public function test_unpaid_cancel_wins_and_late_ipn_does_not_reopen_or_release_twice(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        Subscription::where('tenant_id', $tenant->id)->update(['ends_at' => now()->subSecond()]);
        $this->cancel($order)->assertOk();
        $this->notify($ipn);
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->financial_status);
        $this->assertDatabaseCount('order_refunds', 0);
        $this->assertReleased($level, $reservation);
        $exception = PaymentReconciliation::query()->where('order_id', $order->id)->sole();
        $this->assertContains($exception->issue, ['order_not_pending', 'late']);
        Http::assertNothingSent();
    }

    public function test_paid_cancel_requires_matching_evidence_and_unfulfilled_status(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $order->update(['financial_status' => 'paid']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_payment_evidence_missing');
        $order->update(['financial_status' => 'pending']);
        $this->notify($ipn);
        $order->update(['fulfillment_status' => 'fulfilled']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_after_dispatch');
        $this->assertDatabaseCount('order_refunds', 0);
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertSame(2, (int) $level->fresh()->committed);
    }

    public function test_previous_confirmed_refund_is_subtracted_but_unresolved_refund_blocks_cancellation(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $manual = OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 25000, 'reason' => 'Previous partial refund', 'status' => 'pending', 'is_sandbox' => true, 'requested_by' => $owner->id]);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $manual->update(['status' => 'approved']);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $this->assertSame('reserved', $reservation->fresh()->status);
        $manual->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $hold = OrderServiceRequest::create(['order_id' => $order->id, 'type' => 'refund', 'status' => 'pending', 'amount_dong' => 10000, 'reason' => 'Unresolved request', 'idempotency_key' => Str::uuid()->toString()]);
        $this->cancel($order)->assertUnprocessable()->assertJsonPath('code', 'cancel_refund_in_progress');
        $hold->update(['status' => 'rejected']);
        $this->cancel($order)->assertOk();
        $this->assertSame(75000, OrderRefund::where('cancellation_order_id', $order->id)->sole()->amount_dong);
        $this->assertReleased($level, $reservation);
    }

    public function test_read_only_member_cannot_cancel_or_see_cancel_action(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['orders.view']]);
        Sanctum::actingAs($staff);
        $show = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertNotContains('cancel', $show->json('data.allowed_actions'));
        $show->assertJsonMissingPath('data.merchant_cancellation');
        $this->cancel($order)->assertForbidden();
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertDatabaseCount('order_refunds', 0);
    }

    public function test_fully_refunded_order_does_not_create_another_refund(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 100000, 'reason' => 'Previous full refund', 'status' => 'confirmed', 'confirmed_at' => now(), 'is_sandbox' => true, 'requested_by' => $owner->id]);
        $order->update(['financial_status' => 'refunded']);
        $this->cancel($order)->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->financial_status);
        $this->assertDatabaseCount('order_refunds', 1);
        $this->assertDatabaseMissing('order_refunds', ['cancellation_order_id' => $order->id]);
        $this->assertReleased($level, $reservation);
    }

    public function test_failure_releasing_reservation_rolls_back_refund_and_order_state(): void
    {
        [$tenant] = $this->actingAsTenantRole();
        [$order, $level, $reservation, $ipn] = $this->fixture($tenant->id);
        $this->notify($ipn);
        $reservation->update(['quantity' => 1]);
        $this->cancel($order)->assertUnprocessable();
        $this->assertSame('open', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->financial_status);
        $this->assertSame('reserved', $reservation->fresh()->status);
        $this->assertSame(2, (int) $level->fresh()->committed);
        $this->assertDatabaseCount('order_refunds', 0);
        $this->assertDatabaseMissing('payment_events', ['order_id' => $order->id, 'event_type' => 'refund_requested']);
    }

    public function test_cancellation_marker_migration_rolls_back_and_reapplies(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_26_100001_add_cancellation_order_id_to_order_refunds.php');
        $this->assertTrue(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('order_refunds', 'cancellation_order_id'));
    }

    private function fixture(string $tenantId): array
    {
        $variant = $this->makeCheckoutVariant('50000', 3);
        $order = Order::create(['order_number' => 'ORD-'.Str::random(12), 'customer_name' => 'Test customer', 'customer_phone' => '0901234567', 'shipping_address' => ['address' => 'Test street'], 'payment_method' => 'banking', 'subtotal' => 100000, 'grand_total' => 100000]);
        $order->items()->create(['variant_id' => $variant->id, 'product_name' => 'Test product', 'sku' => $variant->sku, 'quantity' => 2, 'price' => 50000, 'total' => 100000]);
        $location = Location::create(['name' => 'Test warehouse', 'code' => 'WH-TEST', 'is_default' => true, 'is_active' => true, 'is_fulfillment' => true]);
        $level = InventoryLevel::create(['location_id' => $location->id, 'variant_id' => $variant->id, 'on_hand' => 5, 'committed' => 2, 'available' => 3]);
        $reservation = InventoryReservation::create(['checkout_id' => $order->order_number, 'location_id' => $location->id, 'variant_id' => $variant->id, 'quantity' => 2, 'status' => 'reserved', 'expires_at' => now()->addHour()]);
        $connection = BankHubConnection::create(['tenant_id' => $tenantId, 'company_xid' => Str::uuid()->toString(), 'account_xid' => Str::uuid()->toString(), 'bank_bin' => '970422', 'qr_status' => 'ready', 'bank_name' => 'MBBank', 'account_number' => '0123456789', 'account_holder' => 'TEST CUSTOMER', 'accounts_checked_at' => now()]);
        $payment = $order->bankHubPayment()->create(['transfer_code' => 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $order->order_number), 0, 16)), 'token_hash' => hash('sha256', Str::random(48)), 'account_xid' => $connection->account_xid, 'bank_bin' => $connection->bank_bin, 'bank_name' => $connection->bank_name, 'account_number' => $connection->account_number, 'account_holder' => $connection->account_holder, 'amount_vnd' => 100000]);

        return [$order, $level, $reservation, ['transfer_type' => 'credit', 'bank_account_xid' => $connection->account_xid, 'account_number' => $connection->account_number, 'transaction_id' => Str::uuid()->toString(), 'amount' => 100000, 'content' => $payment->transfer_code]];
    }

    private function notify(array $ipn): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $ipn, ['Authorization' => 'Apikey sandbox-ipn-key'])->assertOk();
    }

    private function cancel(Order $order): TestResponse
    {
        return $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'cancelled']);
    }

    private function assertReleased(InventoryLevel $level, InventoryReservation $reservation): void
    {
        $this->assertSame('released', $reservation->fresh()->status);
        $this->assertSame(5, (int) $level->fresh()->on_hand);
        $this->assertSame(0, (int) $level->fresh()->committed);
        $this->assertSame(5, (int) $level->fresh()->available);
    }
}
