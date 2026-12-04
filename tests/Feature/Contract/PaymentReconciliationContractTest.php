<?php

namespace Tests\Feature\Contract;

use App\Models\Order;
use App\Models\PaymentReconciliation;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

/**
 * Reconciliation exceptions are an auditable, permission-gated merchant view.
 * The stored/returned evidence must never carry a foreign account number or the
 * raw transfer content.
 */
class PaymentReconciliationContractTest extends TenantApiTestCase
{
    public function test_list_is_permission_gated_and_sanitized(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder('ORD-RECON-1');

        PaymentReconciliation::create([
            'order_id' => $order->id,
            'source' => 'bank_hub_ipn',
            'issue' => 'unmatched_reference',
            'transaction_id' => 'TX-1',
            'transfer_code' => 'BH1XABCDEF0123456789',
            'expected_dong' => 240000,
            'received_dong' => 240000,
            'payload' => [
                'received_account_last4' => '9999',
                'account_matches_shop' => false,
                // Even if a legacy row held these, the resource must not emit them.
                'account_number' => '9999999999',
                'content' => 'RAW SECRET CONTENT',
            ],
            'status' => 'open',
        ]);

        $response = $this->getJson($this->adminUrl('admin/payment-reconciliations'))->assertOk();

        $response->assertJsonPath('data.0.issue', 'unmatched_reference');
        $response->assertJsonPath('data.0.order_number', 'ORD-RECON-1');
        $response->assertJsonPath('data.0.account_matches_shop', false);
        $this->assertStringNotContainsString('9999999999', $response->getContent());
        $this->assertStringNotContainsString('RAW SECRET CONTENT', $response->getContent());
    }

    public function test_staff_without_order_view_cannot_list_reconciliations(): void
    {
        $this->actingAsTenantRole('owner');
        PaymentReconciliation::create([
            'order_id' => null,
            'source' => 'bank_hub_ipn',
            'issue' => 'duplicate',
            'transaction_id' => 'TX-2',
            'expected_dong' => 1,
            'received_dong' => 1,
            'status' => 'open',
        ]);

        $this->actingAsTenantRole('staff');
        // Grant an unrelated permission set so `orders.view` is absent.
        $user = User::factory()->create();
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['inventory.view'],
        ]);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        $this->getJson($this->adminUrl('admin/payment-reconciliations'))->assertForbidden();
    }

    private function makeOrder(string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'payment_method' => 'banking',
            'grand_total' => '240000.00',
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);
    }
}
