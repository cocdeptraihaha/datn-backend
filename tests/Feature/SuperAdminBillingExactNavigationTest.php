<?php

namespace Tests\Feature;

use App\Models\PlatformInvoice;
use App\Models\SaasPaymentReconciliation;
use App\Models\SaasTransaction;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminBillingExactNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'http://platform.localhost/api/superadmin';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);
    }

    public function test_billing_viewer_can_follow_exact_invoice_transaction_and_reconciliation_filters_without_mixing_shops(): void
    {
        Sanctum::actingAs(User::factory()->create(['platform_role' => 'platform_viewer', 'is_super_admin' => false]));
        $a = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $b = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $invoice = $this->invoice($a, 'INV-EXACT');
        $sameShopOther = $this->invoice($a, 'INV-OTHER-SAME-SHOP');
        $otherShop = $this->invoice($b, 'INV-OTHER-SHOP');

        $tx = $this->transaction($a, $invoice, 'TX-EXACT');
        $second = $this->transaction($a, $invoice, 'TX-REFUND', 'refund');
        $wrongTx = $this->transaction($a, $sameShopOther, 'TX-WRONG-INVOICE');
        $this->transaction($b, $otherShop, 'TX-OTHER-SHOP');
        $this->transaction($b, $invoice, 'TX-INCONSISTENT-ASSOCIATION');

        $case = $this->reconciliation($a, $invoice, 'EVENT-EXACT');
        $otherCase = $this->reconciliation($a, $invoice, 'EVENT-RESOLVED', 'resolved');
        $wrongCase = $this->reconciliation($a, $sameShopOther, 'EVENT-WRONG-INVOICE');
        $this->reconciliation($b, $otherShop, 'EVENT-OTHER-SHOP');
        $this->reconciliation($b, $invoice, 'EVENT-INCONSISTENT-ASSOCIATION');

        $filters = '&tenant_id='.urlencode($a->id);
        $this->getJson(self::BASE.'/invoices?invoice_id='.$invoice->id.$filters)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $invoice->id);
        $this->getJson(self::BASE.'/invoices?invoice_id='.$invoice->id.'&tenant_id='.urlencode($b->id))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::BASE.'/invoices?invoice_id=999999')
            ->assertOk()->assertJsonCount(0, 'data');

        $filtered = self::BASE.'/transactions?platform_invoice_id='.$invoice->id;
        $this->getJson($filtered)
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $tx->id);
        $this->getJson($filtered.$filters.'&transaction_id='.$tx->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx->id);
        $this->getJson($filtered.$filters.'&transaction_id='.$wrongTx->id)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($filtered.'&tenant_id='.urlencode($b->id))
            ->assertOk()->assertJsonCount(0, 'data');

        $reconciliation = self::BASE.'/billing/reconciliation?platform_invoice_id='.$invoice->id;
        $this->getJson($reconciliation)
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $otherCase->id)
            ->assertJsonPath('data.1.id', $case->id);
        $this->getJson($reconciliation.$filters.'&reconciliation_id='.$case->id.'&status=open')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $case->id);
        $this->getJson($reconciliation.$filters.'&reconciliation_id='.$wrongCase->id)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($reconciliation.'&tenant_id='.urlencode($b->id))
            ->assertOk()->assertJsonCount(0, 'data');

        // The invoice modal's read-only reconciliation must be scoped to the
        // same invoice and tenant too, rather than counting an unrelated row.
        $this->getJson(self::BASE.'/invoices/'.$invoice->id.'/reconcile')
            ->assertOk()->assertJsonPath('data.invoice.id', $invoice->id)
            ->assertJsonCount(2, 'data.transactions')
            ->assertJsonCount(2, 'data.reconciliation_cases')
            ->assertJsonPath('data.totals.payments', '100000.00')
            ->assertJsonPath('data.totals.refunds', '100000.00');

        foreach ([
            '/invoices?invoice_id=-1',
            '/transactions?transaction_id=0',
            '/transactions?platform_invoice_id=invalid',
            '/billing/reconciliation?reconciliation_id=invalid',
        ] as $path) {
            $this->getJson(self::BASE.$path)->assertUnprocessable();
        }
        $this->postJson(self::BASE.'/billing/sepay-sandbox/events', [])->assertForbidden();
    }

    public function test_exact_filters_do_not_bypass_billing_view_permission(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $invoice = $this->invoice($tenant, 'INV-PRIVATE');
        foreach ([
            User::factory()->create(['platform_role' => 'platform_ops', 'is_super_admin' => false]),
            User::factory()->create(['platform_role' => null, 'is_super_admin' => false]),
        ] as $actor) {
            Sanctum::actingAs($actor);
            foreach ([
                '/invoices?invoice_id=1&tenant_id=fixture',
                '/transactions?platform_invoice_id=1&transaction_id=1&tenant_id=fixture',
                '/billing/reconciliation?platform_invoice_id=1&reconciliation_id=1&tenant_id=fixture',
                '/invoices/'.$invoice->id.'/reconcile',
            ] as $path) {
                $response = $this->getJson(self::BASE.$path);
                $this->assertSame(403, $response->status(), 'Unauthorized billing route '.$path);
            }
        }
    }

    private function invoice(Tenant $tenant, string $number): PlatformInvoice
    {
        return PlatformInvoice::create([
            'tenant_id' => $tenant->id,
            'invoice_number' => $number,
            'amount' => 100000,
            'status' => 'paid',
        ]);
    }

    private function transaction(Tenant $tenant, PlatformInvoice $invoice, string $externalId, string $type = 'payment'): SaasTransaction
    {
        return SaasTransaction::create([
            'tenant_id' => $tenant->id,
            'platform_invoice_id' => $invoice->id,
            'external_id' => $externalId,
            'type' => $type,
            'status' => 'succeeded',
            'amount' => 100000,
            'environment' => 'sandbox',
        ]);
    }

    private function reconciliation(Tenant $tenant, PlatformInvoice $invoice, string $eventId, string $status = 'open'): SaasPaymentReconciliation
    {
        return SaasPaymentReconciliation::create([
            'tenant_id' => $tenant->id,
            'platform_invoice_id' => $invoice->id,
            'provider' => 'sepay_sandbox',
            'event_id' => $eventId,
            'issue' => 'underpaid',
            'status' => $status,
            'expected_amount' => 100000,
            'received_amount' => 90000,
        ]);
    }
}
