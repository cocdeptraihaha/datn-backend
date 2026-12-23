<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);
        $this->superadmin = User::factory()->create(['is_super_admin' => true]);
    }

    private function makeTenant(string $id, User $owner): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => $id, 'status' => 'active']));
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);

        return $tenant;
    }

    public function test_per_shop_subscription_is_idempotent_isolated_and_renewal_is_sandboxed(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $a = $this->makeTenant('billing-a', $owner);
        $b = $this->makeTenant('billing-b', $owner);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);
        $basic = Plan::create(['name' => 'Basic', 'slug' => 'basic', 'price' => 50000, 'interval' => 'month']);

        $first = $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $pro->id,
            'idempotency_key' => 'key-a1',
        ])->assertOk();
        $firstId = $first->json('data.id');
        $this->assertSame('pro', $first->json('data.plan.slug'));

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $pro->id,
            'idempotency_key' => 'key-a1',
        ])->assertOk()->assertJsonPath('data.id', $firstId);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $a->id)->count());

        $second = $this->postJson("http://platform.localhost/api/superadmin/tenants/{$b->id}/subscription", [
            'plan_id' => $basic->id,
            'idempotency_key' => 'key-b1',
        ])->assertOk();
        $bSubId = $second->json('data.id');

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$a->id}/subscription", [
            'plan_id' => $basic->id,
            'idempotency_key' => 'key-a2',
        ])->assertOk()->assertJsonPath('data.plan.slug', 'basic');

        $this->assertSame('cancelled', Subscription::query()->find($firstId)->status);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $a->id)->where('status', 'active')->count());
        $stillB = Subscription::query()->find($bSubId);
        $this->assertSame('active', $stillB->status);
        $this->assertSame($basic->id, $stillB->plan_id);

        $activeA = Subscription::query()->where('tenant_id', $a->id)->where('status', 'active')->sole();
        $previousEnd = $activeA->ends_at->toIso8601String();

        $renewed = $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew", [
            'idempotency_key' => 'renew-a1',
        ])->assertOk();
        $renewed->assertJsonPath('data.invoice.status', 'paid');
        $renewed->assertJsonPath('data.transaction.gateway', 'sepay_sandbox');
        $renewed->assertJsonPath('data.transaction.environment', 'sandbox');
        $newEnd = $renewed->json('data.subscription.ends_at');
        $this->assertNotSame($previousEnd, $newEnd);
        $this->assertSame(1, PlatformInvoice::query()->where('subscription_id', $activeA->id)->count());
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $renewed->json('data.invoice.id'))->count());

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew", [
            'idempotency_key' => 'renew-a1',
        ])->assertOk()->assertJsonPath('data.subscription.ends_at', $newEnd);
        $this->assertSame(1, PlatformInvoice::query()->where('subscription_id', $activeA->id)->count());
        $this->assertSame(1, SaasTransaction::query()->count());

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/cancel", ['reason' => 'Test cancel'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$activeA->id}/renew")
            ->assertStatus(422);

        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$bSubId}/expire")
            ->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_incoming_payment_requires_amount_reference_expiry_state_and_sandbox_and_queues_mismatches(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('billing-verify', $owner);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-v', 'price' => 100000, 'interval' => 'month']);

        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 99000,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100001,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => 'WRONG-REFERENCE',
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => $invoice['invoice_number'],
            'environment' => 'production',
        ])->assertStatus(422)->assertJsonValidationErrors('payment');

        $reconciliation = $this->getJson('http://platform.localhost/api/superadmin/billing/reconciliation?status=open')
            ->assertOk();
        $issues = collect($reconciliation->json('data'))->pluck('issue')->all();
        $this->assertContains('underpaid', $issues);
        $this->assertContains('overpaid', $issues);
        $this->assertContains('reference_mismatch', $issues);
        $this->assertContains('environment_invalid', $issues);

        // Expired invoice cannot be paid with a valid reference/amount either.
        $this->travel(8)->days();
        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => 100000,
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);

        $this->travelBack();
        $second = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->json('data');
        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'evt-underpaid',
            'type' => 'invoice.paid',
            'payload' => [
                'invoice_id' => $second['id'],
                'reference' => $second['invoice_number'],
                'amount' => '99999',
                'environment' => 'sandbox',
            ],
        ])->assertOk()->assertJsonPath('data.outcome', 'underpaid');
        $this->assertSame('pending', PlatformInvoice::query()->find($second['id'])->status);
        $this->assertSame(
            'needs_reconciliation',
            $this->getJson("http://platform.localhost/api/superadmin/invoices/{$second['id']}/reconcile")->json('data.status')
        );
        $this->assertSame(0, SaasTransaction::query()->where('platform_invoice_id', $second['id'])->count());
    }

    public function test_payment_never_extends_cancelled_or_superseded_subscription(): void
    {
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('billing-plan-state', $owner);
        $planA = Plan::create(['name' => 'A', 'slug' => 'plan-a', 'price' => 100000, 'interval' => 'month']);
        $planB = Plan::create(['name' => 'B', 'slug' => 'plan-b', 'price' => 200000, 'interval' => 'month']);

        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $invoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'subscription_id' => $subscription->id,
        ])->assertCreated()->json('data');

        $endsBefore = $subscription->fresh()->ends_at->toIso8601String();
        $this->postJson("http://platform.localhost/api/superadmin/subscriptions/{$subscription->id}/cancel", ['reason' => 'test'])
            ->assertOk();

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$invoice['id']}/pay", [
            'amount' => $invoice['amount'],
            'reference' => $invoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($invoice['id'])->status);
        $this->assertSame($endsBefore, $subscription->fresh()->ends_at->toIso8601String());
        $this->assertSame('cancelled', $subscription->fresh()->status);

        $oldSub = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $oldInvoice = $this->postJson('http://platform.localhost/api/superadmin/invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $planA->id,
            'subscription_id' => $oldSub->id,
        ])->assertCreated()->json('data');
        Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $planB->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        $this->postJson("http://platform.localhost/api/superadmin/invoices/{$oldInvoice['id']}/pay", [
            'amount' => $oldInvoice['amount'],
            'reference' => $oldInvoice['invoice_number'],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('pending', PlatformInvoice::query()->find($oldInvoice['id'])->status);
        $this->assertSame('active', $oldSub->fresh()->status);
    }
}
