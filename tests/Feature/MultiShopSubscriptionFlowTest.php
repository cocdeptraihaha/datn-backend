<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Checkout\SalesEntitlementService;
use App\Services\Platform\BillingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class MultiShopSubscriptionFlowTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'subscription.default_plan_slug' => 'starter',
            'subscription.trial_days' => 7,
        ]);
    }

    private function poolTenant(string $id): Tenant
    {
        return Tenant::withoutEvents(fn () => Tenant::create([
            'id' => $id,
            'status' => 'pool',
            'store_name' => 'Cửa hàng mẫu',
        ]));
    }

    private function plan(string $slug, string $name, float $price): Plan
    {
        return Plan::create([
            'name' => $name,
            'slug' => $slug,
            'price' => $price,
            'interval' => 'month',
            'is_active' => true,
        ]);
    }

    private function unassignedActiveSubscription(User $owner, Plan $plan): Subscription
    {
        return Subscription::create([
            'user_id' => $owner->id,
            'tenant_id' => null,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonthNoOverflow(),
        ]);
    }

    public function test_newly_created_active_plan_is_available_after_merchant_onboarding_and_coupon_is_applied(): void
    {
        config(['services.sepay_saas.environment' => 'sandbox']);
        $starter = $this->plan('starter', 'Starter', 100000);
        $owner = User::factory()->create();
        $pool = $this->poolTenant('plan-onboarding-pool');
        Sanctum::actingAs($owner);
        $this->getJson('http://localhost/api/subscription/plans')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'plan-onboard', 'domain' => 'plan-onboard', 'store_name' => 'Plan onboarding demo',
        ])->assertCreated()->assertJsonPath('data.id', $pool->id);

        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $planId = $this->postJson('http://platform.localhost/api/superadmin/plans', [
            'name' => 'New Annual Plan', 'slug' => 'new-annual-plan', 'price' => 500000,
            'interval' => 'year', 'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->postJson('http://platform.localhost/api/superadmin/plans', [
            'name' => 'Inactive Plan', 'slug' => 'inactive-plan', 'price' => 100000,
            'interval' => 'month', 'is_active' => false,
        ])->assertCreated();
        $this->postJson('http://platform.localhost/api/superadmin/coupons', [
            'code' => 'DEMO10', 'discount_type' => 'percent', 'value' => 10,
            'plan_id' => $planId, 'billing_interval' => 'year', 'is_active' => true,
        ])->assertCreated();

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $pool->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.status', 'trialing')->assertJsonPath('data.subscription.plan.id', $starter->id);
        $this->withHeader('X-Tenant-Id', $pool->id)->getJson('http://localhost/api/subscription/plans')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.id', $planId);
        $invoiceUrl = 'http://localhost/api/subscription/invoices';
        $this->postJson($invoiceUrl, ['tenant_id' => $pool->id, 'plan_id' => $planId, 'coupon_code' => 'INVALID'])
            ->assertUnprocessable()->assertJsonValidationErrors('coupon_code');
        $this->postJson($invoiceUrl, ['tenant_id' => $pool->id, 'plan_id' => $planId, 'coupon_code' => 'DEMO10'])
            ->assertCreated()->assertJsonPath('data.plan_id', $planId)->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.subtotal', '500000.00')->assertJsonPath('data.discount_amount', '50000.00')
            ->assertJsonPath('data.amount', '450000.00')->assertJsonPath('data.coupon_code', 'DEMO10');
        $this->assertSame(0, SaasTransaction::query()->count());
    }

    public function test_two_shops_same_owner_use_explicit_unassigned_plan_and_isolated_merchant_platform_views(): void
    {
        $plan = $this->plan('starter', 'Starter', 100000);
        $pro = $this->plan('pro', 'Pro', 200000);
        $owner = User::factory()->create();
        $poolA = $this->poolTenant('multi-pool-a');
        $poolB = $this->poolTenant('multi-pool-b');

        Sanctum::actingAs($owner);

        $this->postJson('http://localhost/api/subscription/trial')
            ->assertCreated()
            ->assertJsonPath('meta.can_provision_new_store', true);

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'multi-a',
            'domain' => 'multi-a',
            'store_name' => 'Shop A',
        ])->assertCreated()->assertJsonPath('data.id', $poolA->id);

        $subA = Subscription::query()->where('tenant_id', $poolA->id)->sole();
        $this->assertSame('trialing', $subA->status);
        $this->assertSame($owner->id, $subA->user_id);

        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.can_create_store', true)
            ->assertJsonPath('data.can_provision_new_store', false);

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'multi-b',
            'domain' => 'multi-b',
            'store_name' => 'Shop B',
        ])->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertSame('pool', $poolB->fresh()->status);
        $this->assertDatabaseMissing('domains', ['domain' => 'multi-b.localhost']);

        $this->postJson('http://localhost/api/subscription/subscribe', ['plan_id' => $plan->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'subscription_requires_store');
        $this->assertSame(0, Subscription::query()->where('tenant_id', null)->where('user_id', $owner->id)->count());

        $newUnassigned = $this->unassignedActiveSubscription($owner, $plan);
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.can_provision_new_store', true);
        $this->assertSame('trialing', $subA->fresh()->status);

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'multi-b',
            'domain' => 'multi-b',
            'store_name' => 'Shop B',
        ])->assertCreated()->assertJsonPath('data.id', $poolB->id);
        $subB = Subscription::query()->where('tenant_id', $poolB->id)->sole();
        $this->assertSame($newUnassigned->id, $subB->id);
        $this->assertSame('active', $subB->status);
        $this->assertSame($plan->id, $subB->plan_id);
        $this->assertSame(2, Subscription::query()->whereIn('tenant_id', [$poolA->id, $poolB->id])->count());
        $this->assertSame('trialing', $subA->fresh()->status);
        $this->assertSame($poolA->id, $subA->fresh()->tenant_id);
        $this->assertSame($poolB->id, $subB->fresh()->tenant_id);

        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $subA->id)
            ->assertJsonPath('data.subscription.tenant_id', $poolA->id)
            ->assertJsonPath('data.status', 'trialing');
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $subB->id)
            ->assertJsonPath('data.subscription.tenant_id', $poolB->id)
            ->assertJsonPath('data.status', 'active');

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($superadmin);
        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$poolA->id}/subscription", [
            'plan_id' => $pro->id,
            'idempotency_key' => 'multi-pro-a',
        ])->assertOk()->assertJsonPath('data.plan.slug', 'pro');

        $this->assertSame('cancelled', $subA->fresh()->status);
        $activeA = Subscription::query()->where('tenant_id', $poolA->id)->where('status', 'active')->sole();
        $this->assertSame($pro->id, $activeA->plan_id);
        $this->assertSame('active', $subB->fresh()->status);
        $this->assertSame($plan->id, $subB->fresh()->plan_id);
        $this->assertSame($newUnassigned->id, $subB->fresh()->id);

        $this->getJson("http://platform.localhost/api/superadmin/tenants/{$poolA->id}/subscriptions")
            ->assertOk();
        $this->assertCount(2, Subscription::query()->where('tenant_id', $poolA->id)->get());
        $this->assertCount(1, Subscription::query()->where('tenant_id', $poolB->id)->get());

        $this->getJson("http://platform.localhost/api/superadmin/subscriptions?tenant_id={$poolB->id}")
            ->assertOk()->assertJsonPath('meta.total', 1);

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.subscription.plan.slug', 'pro');
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.subscription.id', $subB->id)
            ->assertJsonPath('data.subscription.plan.slug', 'starter');

        $this->assertSame(0, SaasTransaction::query()->count());
        $invoiceB = PlatformInvoice::query()->where('tenant_id', $poolB->id)->sole();
        $this->assertSame('pending', $invoiceB->status);
        $this->assertNull($invoiceB->paid_at);
        $this->assertNull($invoiceB->payment_method);
        $this->assertSame('sandbox', $invoiceB->environment);
        $this->assertNotNull($invoiceB->expires_at);
    }

    public function test_additional_shop_waits_for_its_own_paid_plan_without_another_trial(): void
    {
        config(['services.sepay_saas.environment' => 'sandbox']);
        $starter = $this->plan('starter', 'Starter', 100000);
        $pro = $this->plan('pro', 'Pro', 200000);
        $owner = User::factory()->create();
        $poolA = $this->poolTenant('paid-setup-a');
        $poolB = $this->poolTenant('paid-setup-b');
        $poolC = $this->poolTenant('paid-setup-c');
        Sanctum::actingAs($owner);
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'setup-a', 'domain' => 'setup-a', 'purchase_after_creation' => true,
        ])->assertStatus(402);
        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'setup-a', 'domain' => 'setup-a',
        ])->assertCreated()->assertJsonPath('meta.requires_payment', false);
        $subA = Subscription::query()->where('tenant_id', $poolA->id)->sole();
        $this->assertSame($starter->id, $subA->plan_id);
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()->assertJsonPath('data.can_create_unpaid_store', true);
        $lock = Cache::lock('store-provisioning:'.$owner->id, 300);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('http://localhost/api/auth/stores', [
                'store_id' => 'setup-b', 'domain' => 'setup-b', 'purchase_after_creation' => true,
            ])->assertConflict()->assertJsonPath('code', 'store_provisioning_in_progress');
            $this->assertSame('pool', $poolB->fresh()->status);
        } finally {
            $lock->release();
        }

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'setup-b', 'domain' => 'setup-b', 'purchase_after_creation' => true,
        ])->assertCreated()->assertJsonPath('data.id', $poolB->id)->assertJsonPath('meta.requires_payment', true);
        $this->assertSame(1, Subscription::query()->where('user_id', $owner->id)->count());
        $this->assertSame('trialing', $subA->fresh()->status);
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()->assertJsonPath('data.can_create_unpaid_store', false)
            ->assertJsonPath('data.pending_store.id', $poolB->id);
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'setup-c', 'domain' => 'setup-c', 'purchase_after_creation' => true,
        ])->assertStatus(402);
        $this->assertSame('pool', $poolC->fresh()->status);
        $this->postJson('http://localhost/api/subscription/trial')->assertUnprocessable();
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.subscription', null)->assertJsonPath('data.status', 'none');
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription/entitlements')
            ->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.limits.products', 0);
        $this->assertFalse(app(SalesEntitlementService::class)->hasActive($poolB->fresh()));
        $this->withHeader('X-Tenant-Id', $poolB->id)->postJson('http://localhost/api/subscription/invoices', [
            'tenant_id' => $poolB->id, 'plan_id' => $pro->id,
        ])->assertCreated()->assertJsonPath('data.tenant_id', $poolB->id)
            ->assertJsonPath('data.plan_id', $pro->id)->assertJsonPath('data.status', 'pending');
        $this->assertSame(1, Subscription::query()->where('user_id', $owner->id)->count());
        $this->assertSame(0, SaasTransaction::query()->count());
        $this->assertSame('trialing', $subA->fresh()->status);
        // Local sandbox settlement uses the existing verified payment service; no network.
        $invoice = PlatformInvoice::query()->where('tenant_id', $poolB->id)->sole();
        try {
            app(BillingService::class)->payInvoiceSandbox($invoice, $owner, 'local-underpaid-setup-test', [
                'reference' => $invoice->invoice_number, 'amount' => '199999',
                'currency' => 'VND', 'environment' => 'sandbox',
            ]);
            $this->fail('Underpaid invoice must not activate the shop.');
        } catch (ValidationException) {
            $this->assertSame('pending', $invoice->fresh()->status);
            $this->assertFalse(app(SalesEntitlementService::class)->hasActive($poolB->fresh()));
        }

        app(BillingService::class)->payInvoiceSandbox($invoice, $owner, 'local-paid-setup-test', [
            'reference' => $invoice->invoice_number, 'amount' => '200000',
            'currency' => 'VND', 'environment' => 'sandbox',
        ]);
        $this->assertSame('paid', $invoice->fresh()->status);
        $subB = Subscription::query()->where('tenant_id', $poolB->id)->sole();
        $this->assertSame($pro->id, $subB->plan_id);
        $this->assertSame('active', $subB->status);
        $this->assertTrue(app(SalesEntitlementService::class)->hasActive($poolB->fresh()));
        $this->assertSame('trialing', $subA->fresh()->status);
        $this->assertSame(1, SaasTransaction::query()->count());
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()->assertJsonPath('data.can_create_unpaid_store', true)
            ->assertJsonPath('data.pending_store', null);
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'setup-c', 'domain' => 'setup-c', 'purchase_after_creation' => true,
        ])->assertCreated()->assertJsonPath('data.id', $poolC->id);
        $this->assertSame(0, Subscription::query()->where('tenant_id', $poolC->id)->count());

    }

    public function test_trial_expiry_does_not_self_activate_or_cross_shops_and_never_marks_invoices_paid(): void
    {
        $plan = $this->plan('starter', 'Starter', 100000);
        $owner = User::factory()->create();
        $poolA = $this->poolTenant('expire-pool-a');
        $poolB = $this->poolTenant('expire-pool-b');
        Sanctum::actingAs($owner);

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'expire-a',
            'domain' => 'expire-a',
        ])->assertCreated();
        $subA = Subscription::query()->where('tenant_id', $poolA->id)->sole();
        $aTrialEndsBefore = $subA->trial_ends_at->toIso8601String();
        $aEndsBefore = $subA->ends_at->toIso8601String();

        $this->unassignedActiveSubscription($owner, $plan);
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'expire-b',
            'domain' => 'expire-b',
        ])->assertCreated();
        $subB = Subscription::query()->where('tenant_id', $poolB->id)->sole();
        $bEndsBefore = $subB->ends_at->toIso8601String();
        $bInvoiceBefore = PlatformInvoice::query()->where('tenant_id', $poolB->id)->count();

        $this->travel(8)->days();
        $this->artisan('subscriptions:process')->assertSuccessful();

        $subA->refresh();
        $this->assertSame('expired', $subA->status);
        $this->assertSame($aTrialEndsBefore, $subA->trial_ends_at->toIso8601String());
        $this->assertSame($aEndsBefore, $subA->ends_at->toIso8601String());
        $this->assertSame(0, PlatformInvoice::query()->where('tenant_id', $poolA->id)->count());

        $this->assertSame($bEndsBefore, $subB->fresh()->ends_at->toIso8601String());
        $this->assertSame('active', $subB->fresh()->status);
        $this->assertSame($bInvoiceBefore, PlatformInvoice::query()->where('tenant_id', $poolB->id)->count());

        $this->assertSame(0, SaasTransaction::query()->count());
        $this->assertSame(0, PlatformInvoice::query()->where('status', 'paid')->count());

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.status', 'expired');
        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription/entitlements')
            ->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.limits.products', 0);
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $subB->id)
            ->assertJsonPath('data.status', 'active');

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'expire-c',
            'domain' => 'expire-c',
        ])->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertSame(0, Tenant::query()->where('id', 'expire-c')->count());
        $this->assertSame(2, UserTenant::query()->where('user_id', $owner->id)->count());
    }
}
