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

    public function test_invoice_listing_respects_actual_expiry_and_refund_balance_without_rewriting_history(): void
    {
        $this->travelTo(now()->startOfSecond());
        config([
            'services.sepay_saas.environment' => 'sandbox',
            'platform.billing.vietqr.bank_bin' => '970422',
            'platform.billing.vietqr.account_number' => '123456789',
            'platform.billing.vietqr.account_holder' => 'TEST ONLY',
        ]);
        Sanctum::actingAs($this->superadmin);
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('invoice-expiry-admin', $owner);
        $plan = Plan::create(['name' => 'Expiry', 'slug' => 'expiry-admin', 'price' => 100000, 'interval' => 'month']);
        $url = 'http://platform.localhost/api/superadmin/invoices';
        $payload = ['tenant_id' => $tenant->id, 'plan_id' => $plan->id];

        $first = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.expires_at', now()->addMinutes(15)->toIso8601String())->json('data');
        $legacyExpiry = now()->addDays(7)->toIso8601String();
        $legacy = $this->postJson($url, [...$payload, 'expires_at' => $legacyExpiry])->assertCreated()
            ->assertJsonPath('data.expires_at', $legacyExpiry)->json('data');
        $paid = $this->postJson($url, $payload)->assertCreated()->json('data');
        $this->postJson($url.'/'.$paid['id'].'/pay')->assertOk();
        $this->postJson($url.'/'.$paid['id'].'/refund', ['amount' => 25000, 'reason' => 'Test partial'])
            ->assertOk();
        $this->getJson($url.'?invoice_id='.$paid['id'])->assertOk()
            ->assertJsonPath('data.0.refunded_amount', '25000.00')
            ->assertJsonPath('data.0.status', 'paid');
        $this->postJson($url.'/'.$paid['id'].'/refund', ['amount' => 75000, 'reason' => 'Test remaining'])
            ->assertOk();
        $this->getJson($url.'?invoice_id='.$paid['id'])->assertOk()
            ->assertJsonPath('data.0.refunded_amount', '100000.00');

        $this->travel(899)->seconds();
        $this->getJson($url.'?status=pending&invoice_id='.$first['id'])->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.expires_at', $first['expires_at'])
            ->assertJsonPath('data.0.refunded_amount', '0.00');
        $this->getJson($url.'/'.$first['id'].'/payment-instructions')->assertOk();
        $this->travel(1)->seconds();
        $this->getJson($url.'?status=expired&invoice_id='.$first['id'])->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'expired');
        $this->getJson($url.'?status=pending&invoice_id='.$first['id'])->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($url.'/'.$first['id'])->assertOk()->assertJsonPath('data.status', 'expired');
        $this->getJson($url.'/'.$first['id'].'/reconcile')->assertOk()
            ->assertJsonPath('data.invoice.status', 'expired')->assertJsonPath('data.status', 'not_payable');
        $this->getJson($url.'/'.$first['id'].'/payment-instructions')->assertUnprocessable();
        $this->postJson($url.'/'.$first['id'].'/cancel')->assertUnprocessable();
        $this->postJson($url.'/'.$first['id'].'/pay')->assertUnprocessable();
        $this->postJson('http://platform.localhost/api/superadmin/billing/sepay-sandbox/events', [
            'event_id' => 'late-invoice-expiry-test', 'type' => 'invoice.paid',
            'payload' => ['invoice_id' => $first['id'], 'reference' => $first['invoice_number'],
                'amount' => $first['amount'], 'environment' => 'sandbox'],
        ])->assertOk()->assertJsonPath('data.outcome', 'expired');
        $this->getJson($url.'/'.$first['id'].'/reconcile')->assertOk()
            ->assertJsonPath('data.invoice.status', 'expired')->assertJsonPath('data.status', 'needs_reconciliation');
        $this->assertSame('pending', PlatformInvoice::findOrFail($first['id'])->status);
        $this->assertSame(0, SaasTransaction::query()->where('platform_invoice_id', $first['id'])->count());

        // Paid invoices never become expired; an older explicit window is untouched.
        $this->getJson($url.'?invoice_id='.$paid['id'])->assertOk()->assertJsonPath('data.0.status', 'paid');
        $this->getJson($url.'?invoice_id='.$legacy['id'])->assertOk()
            ->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.0.expires_at', $legacyExpiry);
        $this->postJson($url.'/'.$legacy['id'].'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');

        config(['platform.billing.invoice_expiry_minutes' => 20]);
        $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.expires_at', now()->addMinutes(20)->toIso8601String());

        Sanctum::actingAs($owner);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url.'/'.$first['id'].'/cancel')->assertForbidden();
    }

    public function test_superadmin_renewal_preview_never_reclassifies_expired_invoices_as_cancelled(): void
    {
        $this->travelTo(now()->startOfSecond());
        $owner = User::factory()->create();
        $tenant = $this->makeTenant('expiry-renew-preview', $owner);
        $plan = Plan::create(['name' => 'Renew', 'slug' => 'expiry-renew-preview', 'price' => 100000, 'interval' => 'month', 'is_active' => true]);
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $merchantUrl = 'http://localhost/api/subscription/invoices';
        $payload = ['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'renewal_subscription_id' => $subscription->id];
        Sanctum::actingAs($owner);
        $old = $this->postJson($merchantUrl, [...$payload, 'idempotency_key' => 'preview-old'])->assertCreated()->json('data');

        Sanctum::actingAs($this->superadmin);
        $url = 'http://platform.localhost/api/superadmin/subscriptions/'.$subscription->id;
        $oldPreview = $this->getJson($url.'/renew-preview')->assertOk()
            ->assertJsonPath('data.invoices.0.id', $old['id'])->json('data');
        $this->travel(15)->minutes();
        $this->getJson($url.'/renew-preview')->assertOk()->assertJsonCount(0, 'data.invoices');
        $this->postJson($url.'/renew', [
            'preview_token' => $oldPreview['preview_token'],
            'idempotency_key' => 'late-preview-rejected',
        ])->assertStatus(409)->assertJsonPath('code', 'renewal_preview_stale');
        $this->assertSame('pending', PlatformInvoice::findOrFail($old['id'])->status);

        Sanctum::actingAs($owner);
        $new = $this->postJson($merchantUrl, [...$payload, 'idempotency_key' => 'preview-new'])->assertCreated()->json('data');
        Sanctum::actingAs($this->superadmin);
        $preview = $this->getJson($url.'/renew-preview')->assertOk()
            ->assertJsonCount(1, 'data.invoices')->assertJsonPath('data.invoices.0.id', $new['id'])->json('data');
        $this->postJson($url.'/renew', ['preview_token' => $preview['preview_token'], 'idempotency_key' => 'confirmed-preview'])
            ->assertOk()->assertJsonPath('data.invoice.status', 'paid');
        $this->assertSame('pending', PlatformInvoice::findOrFail($old['id'])->status);
        $this->assertSame('expired', PlatformInvoice::findOrFail($old['id'])->effectiveStatus());
        $this->assertSame('cancelled', PlatformInvoice::findOrFail($new['id'])->status);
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
