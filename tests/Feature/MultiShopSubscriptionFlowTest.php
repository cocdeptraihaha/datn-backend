<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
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

        // Gói đã gắn shop A không cấp shop B; B phải có gói chưa gắn riêng.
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
            ->assertCreated()
            ->assertJsonPath('meta.can_provision_new_store', true);
        $newUnassigned = Subscription::query()->where('tenant_id', null)->where('user_id', $owner->id)->sole();
        $this->assertSame('active', $newUnassigned->status);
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

        // Merchant shop-scoped endpoint trả đúng gói của từng shop.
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

        // Platform đổi gói A không đổi B cùng chủ.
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

        // Phiên merchant hiện hữu thấy đúng thay đổi theo scope shop.
        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.subscription.plan.slug', 'pro');
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()->assertJsonPath('data.subscription.id', $subB->id)
            ->assertJsonPath('data.subscription.plan.slug', 'starter');

        // Hoá đơn sinh ra khi gắn gói là pending sandbox, không tự paid.
        $this->assertSame(0, SaasTransaction::query()->count());
        $invoiceB = PlatformInvoice::query()->where('tenant_id', $poolB->id)->sole();
        $this->assertSame('pending', $invoiceB->status);
        $this->assertNull($invoiceB->paid_at);
        $this->assertNull($invoiceB->payment_method);
        $this->assertSame('sandbox', $invoiceB->environment);
        $this->assertNotNull($invoiceB->expires_at);
    }

    public function test_trial_conversion_and_expiry_do_not_cross_shops_and_never_mark_invoices_paid(): void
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

        $this->postJson('http://localhost/api/subscription/subscribe', ['plan_id' => $plan->id])->assertCreated();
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
        $this->assertSame('active', $subA->status);
        $this->assertSame($bEndsBefore, $subB->fresh()->ends_at->toIso8601String());
        $this->assertSame('active', $subB->fresh()->status);
        $this->assertSame($bInvoiceBefore, PlatformInvoice::query()->where('tenant_id', $poolB->id)->count());

        $invoiceA = PlatformInvoice::query()->where('tenant_id', $poolA->id)->sole();
        $this->assertSame('pending', $invoiceA->status);
        $this->assertNull($invoiceA->paid_at);
        $this->assertNull($invoiceA->payment_method);
        $this->assertNull($invoiceA->transaction_id);
        $this->assertSame('sandbox', $invoiceA->environment);
        $this->assertNotNull($invoiceA->expires_at);
        $this->assertSame(0, SaasTransaction::query()->count());
        $this->assertSame(0, PlatformInvoice::query()->where('status', 'paid')->count());

        // Gói A hết kỳ -> expired, không tự gia hạn, không kéo theo B.
        $subA->forceFill(['ends_at' => now()->subMinute()])->save();
        $this->artisan('subscriptions:process')->assertSuccessful();
        $this->assertSame('expired', $subA->fresh()->status);
        $this->assertSame('active', $subB->fresh()->status);
        $this->assertSame(1, PlatformInvoice::query()->where('tenant_id', $poolA->id)->count());

        // Hết hiệu lực -> admin scope shop A không còn gói hiệu lực; B vẫn có.
        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $poolA->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.status', 'none');
        $this->withHeader('X-Tenant-Id', $poolB->id)->getJson('http://localhost/api/admin/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $subB->id)
            ->assertJsonPath('data.status', 'active');

        // Không còn gói chưa gắn -> không cấp shop thứ ba.
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'expire-c',
            'domain' => 'expire-c',
        ])->assertStatus(402)->assertJsonPath('code', 'subscription_required');
        $this->assertSame(0, Tenant::query()->where('id', 'expire-c')->count());
        $this->assertSame(2, UserTenant::query()->where('user_id', $owner->id)->count());
    }
}
