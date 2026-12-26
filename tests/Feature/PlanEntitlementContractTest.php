<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FeatureFlag;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\AiCapabilityMap;
use App\Services\Ai\AiSettingsService;
use App\Services\Platform\TenantEntitlementService;
use App\Services\Platform\TenantPlanResolver;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class PlanEntitlementContractTest extends TenantApiTestCase
{
    public function test_latest_assigned_period_and_plan_are_authoritative_without_waiting_for_scheduler(): void
    {
        [$tenant, $user] = $this->actingAsTenantRole();
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $subscription->plan->forceFill(['limits' => ['max_products' => null, 'max_staff' => 0, 'max_storage_mb' => 10]])->save();

        $this->getJson($this->adminUrl('admin/subscription/entitlements'))
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.limits.products', null)
            ->assertJsonPath('data.limits.staff', 0)
            ->assertJsonPath('data.limits.storage_mb', 10)
            ->assertJsonPath('data.features.ai_admin', true);

        $subscription->forceFill(['ends_at' => now()->subSecond()])->save();
        $this->getJson($this->adminUrl('admin/subscription/entitlements'))
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.limits.products', 0)
            ->assertJsonPath('data.features.ai_admin', false);
        $this->assertSame('active', $subscription->fresh()->status); // resolver is date-aware and read-only

        $subscription->forceFill(['ends_at' => now()->addDay()])->save();
        $latest = Subscription::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id,
            'plan_id' => $subscription->plan_id, 'status' => 'cancelled',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
        ]);
        $this->assertNull(TenantPlanResolver::current($tenant));
        $this->getJson($this->adminUrl('admin/subscription/entitlements'))
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.active', false);

        $latest->forceFill(['status' => 'active', 'starts_at' => now()->addHour()])->save();
        $this->assertNull(TenantPlanResolver::current($tenant));
        $this->getJson($this->adminUrl('admin/subscription/entitlements'))
            ->assertOk()->assertJsonPath('data.status', 'not_started')->assertJsonPath('data.active', false);
    }

    public function test_no_subscription_blocks_new_resources_and_ai_but_can_edit_and_delete_existing_catalog(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        Subscription::query()->where('tenant_id', $tenant->id)->delete();
        $category = Category::create(['name' => 'Existing category', 'slug' => 'existing-cat']);
        app(AiSettingsService::class)->save(array_fill_keys(AiCapabilityMap::SETTING_KEYS, true));

        $this->getJson($this->adminUrl('admin/subscription/entitlements'))
            ->assertOk()->assertJsonPath('data.status', 'none')
            ->assertJsonPath('data.active', false)->assertJsonPath('data.limits.products', 0);
        $this->getJson($this->adminUrl('admin/categories'))->assertOk();
        $this->postJson($this->adminUrl('admin/categories'), ['name' => 'New category'])
            ->assertUnprocessable()->assertJsonPath('code', 'subscription_required');
        $this->putJson($this->adminUrl("admin/categories/{$category->id}"), ['name' => 'Edited category', 'slug' => 'existing-cat'])
            ->assertOk();
        $this->deleteJson($this->adminUrl("admin/categories/{$category->id}"))->assertOk();

        $this->postJson($this->adminUrl('admin/ai/chat'), ['message' => 'Tổng hợp đơn hàng'])
            ->assertForbidden()->assertJsonPath('code', 'plan_feature_unavailable');
        $this->getJson($this->tenantUrl($domain, 'ai/storefront/status'))
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->getJson($this->adminUrl('admin/ai/settings'))->assertOk()
            ->assertJsonPath('data.settings.merchant', true)
            ->assertJsonPath('data.plan_features.ai_admin', false);
    }

    public function test_ai_feature_flags_are_independent_of_preferences_permissions_and_platform_kill_switch(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole();
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->sole();
        $subscription->plan->forceFill(['features' => ['labels' => ['Core commerce'], 'ai_admin' => false, 'ai_puck' => true, 'ai_storefront' => true]])->save();
        app(AiSettingsService::class)->save(array_fill_keys(AiCapabilityMap::SETTING_KEYS, true));

        $data = $this->getJson($this->adminUrl('admin/ai/settings'))->assertOk()
            ->assertJsonPath('data.plan_features.ai_admin', false)
            ->assertJsonPath('data.plan_features.ai_puck', true)
            ->assertJsonPath('data.settings.merchant', true)
            ->json('data');
        $this->assertContains('layout_create', $data['capabilities']);
        $this->assertNotContains('orders', $data['capabilities']);
        $this->postJson($this->adminUrl('admin/ai/chat'), ['message' => 'Đơn hàng'])
            ->assertForbidden()->assertJsonPath('code', 'plan_feature_unavailable');

        $this->getJson($this->tenantUrl($domain, 'ai/storefront/status'))->assertOk()->assertJsonPath('data.enabled', true);
        FeatureFlag::create(['key' => 'ai_storefront', 'name' => 'Storefront AI kill switch', 'default_enabled' => true, 'is_active' => false]);
        $this->getJson($this->tenantUrl($domain, 'ai/storefront/status'))->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertFalse(app(TenantEntitlementService::class)->features($tenant)['ai_storefront']);
    }

    public function test_pool_tenant_is_not_entitled_even_if_a_subscription_was_erroneously_attached(): void
    {
        [$assigned, $user] = $this->actingAsTenantRole();
        $subscription = Subscription::query()->where('tenant_id', $assigned->id)->sole();
        $pool = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'pool']));
        Subscription::create([
            'tenant_id' => $pool->id,
            'user_id' => $user->id,
            'plan_id' => $subscription->plan_id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
        $this->assertFalse(app(TenantEntitlementService::class)->hasActive($pool));
        $this->assertTrue(app(TenantEntitlementService::class)->hasActive($assigned));
    }

    public function test_superadmin_plan_writes_validate_typed_quotas_and_preserve_legacy_metadata(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $url = 'http://platform.localhost/api/superadmin/plans';
        $payload = ['name' => 'Test entitlements', 'slug' => 'test-entitlement', 'price' => 100000, 'interval' => 'month'];
        $this->postJson($url, $payload + ['limits' => ['max_products' => 1.5]])->assertUnprocessable()->assertJsonValidationErrors(['limits.max_products']);
        $this->postJson($url, $payload + ['limits' => ['new_fake_quota' => 2]])->assertUnprocessable()->assertJsonValidationErrors(['limits.new_fake_quota']);
        $this->postJson($url, $payload + ['features' => ['ai_admin' => 'false']])->assertUnprocessable()->assertJsonValidationErrors(['features.ai_admin']);

        $id = $this->postJson($url, $payload + [
            'limits' => ['max_products' => null, 'max_staff' => 0, 'max_storage_mb' => 1],
            'features' => ['labels' => ['Core'], 'ai_admin' => false, 'ai_puck' => true],
        ])->assertCreated()->assertJsonPath('data.limits.max_staff', 0)
            ->assertJsonPath('data.limits.max_products', null)
            ->assertJsonPath('data.features.ai_admin', false)->json('data.id');

        $existing = Plan::findOrFail($id);
        $existing->forceFill(['limits' => $existing->limits + ['legacy_metadata' => 'must survive']])->save();
        $this->putJson($url.'/'.$id, ['name' => 'Test entitlements renamed', 'limits' => ['max_staff' => null]])
            ->assertOk()->assertJsonPath('data.limits.max_products', null)
            ->assertJsonPath('data.limits.max_storage_mb', 1)
            ->assertJsonPath('data.limits.max_staff', null)
            ->assertJsonPath('data.limits.legacy_metadata', 'must survive')
            ->assertJsonPath('data.features.ai_admin', false);
    }

    public function test_explicit_positive_plan_trial_days_override_platform_default(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $plan = Plan::create([
            'name' => 'Short trial', 'slug' => 'short-trial',
            'price' => 100000, 'interval' => 'month', 'trial_days' => 3, 'is_active' => true,
        ]);
        config(['subscription.default_plan_slug' => $plan->slug]);
        $this->getJson('http://localhost/api/subscription')->assertOk()
            ->assertJsonPath('data.trial_plan.id', $plan->id)
            ->assertJsonPath('data.trial_days', 3);
        $this->postJson('http://localhost/api/subscription/trial')
            ->assertCreated()->assertJsonPath('data.status', 'trialing');

        $subscription = Subscription::query()->where('plan_id', $plan->id)->sole();
        $this->assertTrue($subscription->trial_ends_at->equalTo($subscription->starts_at->copy()->addDays(3)));
    }
}
