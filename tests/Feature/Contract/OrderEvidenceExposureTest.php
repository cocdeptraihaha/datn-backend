<?php

namespace Tests\Feature\Contract;

use App\Models\PaymentEvent;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class OrderEvidenceExposureTest extends TenantApiTestCase
{
    use CreatesOrderFixtures;

    public function test_public_order_lookup_never_exposes_cod_evidence(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-EXP-1');
        $order->update([
            'cod_collected_at' => now(),
            'cod_collected_dong' => 100000,
            'cod_collection_reference' => 'COURIER-SECRET',
        ]);
        PaymentEvent::create([
            'order_id' => $order->id,
            'event_type' => PaymentEvent::CUSTOMER_COLLECTED,
            'actor_type' => 'user',
            'amount_dong' => 100000,
            'evidence_type' => 'courier_reference',
            'evidence_reference' => 'COURIER-SECRET',
            'note' => 'internal audit note',
            'occurred_at' => now(),
        ]);

        $response = $this->getJson($this->tenantUrl($domain, 'orders/ORD-EXP-1'))->assertOk();

        foreach (['cod', 'allowed_actions', 'lifecycle', 'payment_events'] as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }

        $this->assertStringNotContainsString('COURIER-SECRET', $response->getContent());
        $this->assertStringNotContainsString('internal audit note', $response->getContent());
    }

    public function test_admin_detail_exposes_cod_evidence_and_allowed_actions(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-EXP-2');
        $order->update([
            'cod_collected_at' => now(),
            'cod_collected_dong' => 100000,
            'cod_collection_reference' => 'COURIER-OK',
        ]);

        $response = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();

        $response->assertJsonPath('data.cod.collected_dong', 100000);
        $response->assertJsonPath('data.cod.collection_reference', 'COURIER-OK');
        $response->assertJsonPath('data.cod.pending_remittance', true);
        $this->assertContains('record_cod_remittance', $response->json('data.allowed_actions'));
        $this->assertNotContains('record_cod_collection', $response->json('data.allowed_actions'));
    }

    public function test_admin_index_does_not_expose_evidence(): void
    {
        $this->actingAsTenantRole('owner');
        $this->makeOrder('ORD-EXP-3');

        $first = $this->getJson($this->adminUrl('admin/orders'))->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('cod', $first);
        $this->assertArrayNotHasKey('allowed_actions', $first);
    }

    public function test_allowed_actions_never_advertise_actions_the_caller_cannot_perform(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-EXP-4');
        $order->update(['cod_collected_at' => now(), 'cod_collected_dong' => 100000]);

        // Full owner: remittance is owner/admin-only, so it is offered.
        $owner = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertContains('record_cod_remittance', $owner->json('data.allowed_actions'));

        // Staff with orders permissions but not owner: remittance must not be
        // advertised (the endpoint would reject it), while collection stays.
        $tenant = Event::fakeFor(
            fn () => TenantFactory::new()->create(),
        );
        $staff = User::factory()->create();
        UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.update_status', 'fulfillments.update_status'],
        ]);
        Sanctum::actingAs($staff);

        $staffOrder = $this->makeOrder('ORD-EXP-5', [
            'status' => 'confirmed',
            'fulfillment_status' => 'unfulfilled',
        ]);

        $actions = $this->withHeader('X-Tenant-Id', $tenant->id)
            ->getJson($this->adminUrl('admin/orders/'.$staffOrder->id))
            ->assertOk()
            ->json('data.allowed_actions');

        $this->assertContains('record_cod_collection', $actions);
        $this->assertNotContains('record_cod_remittance', $actions);
        $this->assertNotContains('complete', $actions);
        $this->assertContains('dispatch', $actions);
    }

    public function test_paid_order_does_not_advertise_collection_or_cancel(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-EXP-6');
        $order->update(['financial_status' => 'paid', 'cod_collected_at' => now(), 'cod_collected_dong' => 100000]);

        $actions = $this->getJson($this->adminUrl('admin/orders/'.$order->id))
            ->assertOk()
            ->json('data.allowed_actions');

        $this->assertNotContains('record_cod_collection', $actions);
        $this->assertNotContains('cancel', $actions);
    }

    public function test_fulfillment_axis_requires_the_fulfillment_permission_not_just_orders(): void
    {
        $tenant = Event::fakeFor(
            fn () => TenantFactory::new()->create(),
        );
        $staff = User::factory()->create();
        // Only order-status permission, deliberately missing fulfillments.update_status.
        UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.update_status'],
        ]);
        Sanctum::actingAs($staff);

        $order = $this->makeOrder('ORD-EXP-7', [
            'status' => 'confirmed',
            'fulfillment_status' => 'unfulfilled',
        ]);

        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])
            ->assertOk();

        // …but moving shipping without the fulfillment permission is refused.
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])
            ->assertForbidden();

        $this->assertSame('unfulfilled', $order->fresh()->fulfillment_status);
    }

    public function test_staff_with_the_orders_bundle_can_still_move_fulfillment(): void
    {
        [$tenant, $staff] = $this->actingAsTenantRole('staff');
        UserTenant::query()
            ->where('user_id', $staff->id)
            ->where('tenant_id', $tenant->id)
            ->update([
                'permissions' => StaffPermissionCatalog::permissionsForGroups(['orders']),
            ]);

        $order = $this->makeOrder('ORD-EXP-8', [
            'status' => 'confirmed',
            'fulfillment_status' => 'unfulfilled',
        ]);

        $this->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['fulfillment_status' => 'fulfilled'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled');
    }

    public function test_paid_bank_transfer_status_update_returns_refreshed_allowed_actions(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-EXP-9', [
            'payment_method' => 'banking',
            'financial_status' => 'paid',
            'status' => 'open',
            'fulfillment_status' => 'unfulfilled',
        ]);

        $url = $this->adminUrl('admin/orders/'.$order->id.'/status');

        $confirm = $this->putJson($url, ['status' => 'confirmed'])->assertOk();
        $confirm->assertJsonPath('data.status', 'confirmed');
        $confirm->assertJsonPath('data.allowed_actions', ['dispatch']);
        $this->assertArrayNotHasKey('cod', $confirm->json('data'));
        $this->assertArrayNotHasKey('lifecycle', $confirm->json('data'));
        $this->assertArrayNotHasKey('payment_events', $confirm->json('data'));

        $dispatch = $this->putJson($url, ['fulfillment_status' => 'fulfilled'])->assertOk();
        $dispatch->assertJsonPath('data.fulfillment_status', 'fulfilled');
        $dispatch->assertJsonPath('data.allowed_actions', ['mark_delivered']);

        $delivered = $this->putJson($url, ['fulfillment_status' => 'delivered'])->assertOk();
        $delivered->assertJsonPath('data.fulfillment_status', 'delivered');
        $delivered->assertJsonPath('data.allowed_actions', ['complete']);

        $completed = $this->putJson($url, ['status' => 'completed'])->assertOk();
        $completed->assertJsonPath('data.status', 'completed');
        $completed->assertJsonPath('data.allowed_actions', []);
    }

    public function test_status_update_allowed_actions_filter_by_fulfillment_permission(): void
    {
        $tenant = Event::fakeFor(
            fn () => TenantFactory::new()->create(),
        );
        $staff = User::factory()->create();
        UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.update_status'],
        ]);
        Sanctum::actingAs($staff);

        $order = $this->makeOrder('ORD-EXP-10', [
            'payment_method' => 'banking',
            'financial_status' => 'paid',
            'status' => 'open',
            'fulfillment_status' => 'unfulfilled',
        ]);

        $response = $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($this->adminUrl('admin/orders/'.$order->id.'/status'), ['status' => 'confirmed'])
            ->assertOk();

        $this->assertSame([], $response->json('data.allowed_actions'));
        $this->assertSame('confirmed', $response->json('data.status'));
    }
}
