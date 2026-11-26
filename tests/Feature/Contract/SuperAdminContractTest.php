<?php

namespace Tests\Feature\Contract;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\TestCase;

class SuperAdminContractTest extends TestCase
{
    use AssertsJsonShape, RefreshDatabase;

    private const BASE = '/api/superadmin';

    protected function setUp(): void
    {
        parent::setUp();

        // Giữ resolve host thật, tắt provisioning schema của tenant.
        config([
            'tenancy.bootstrappers' => [],
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);

        $admin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($admin);
    }

    private function makeTenant(array $attributes = []): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create($attributes));
    }

    private function url(string $path): string
    {
        return 'http://platform.localhost'.self::BASE.'/'.$path;
    }

    public function test_tenants_index_is_paginated_and_keeps_the_tenant_shape(): void
    {
        $this->makeTenant(['id' => 'shopone', 'status' => 'active']);

        $response = $this->getJson($this->url('tenants'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        // Tenant trải phẳng các key trong cột `data` (vd theme_color), nên chỉ
        // khẳng định các key nền luôn tồn tại thay vì so exact toàn bộ.
        $first = $response->json('data.0');
        foreach (['id', 'created_at', 'updated_at', 'data', 'status', 'features_override', 'domains', 'users', 'active_subscription'] as $key) {
            $this->assertArrayHasKey($key, $first, "tenant thiếu key [{$key}]");
        }
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.id', 'shopone');
    }

    public function test_tenant_show_puts_stats_in_meta(): void
    {
        $this->makeTenant(['id' => 'shoptwo', 'status' => 'active']);

        $response = $this->getJson($this->url('tenants/shoptwo'))->assertOk();

        $this->assertEnvelope($response, ['stats']);
        $response->assertJsonPath('meta.stats.products_count', 0);
        $response->assertJsonPath('meta.stats.orders_count', 0);
        $response->assertJsonPath('data.id', 'shoptwo');
    }

    public function test_tenant_status_update_returns_the_tenant_in_data(): void
    {
        $this->makeTenant(['id' => 'shopthree', 'status' => 'active']);

        $response = $this->putJson($this->url('tenants/shopthree/status'), [
            'status' => 'suspended',
        ])->assertOk();

        $response->assertJsonPath('message', 'Tenant status updated to suspended.');
        $response->assertJsonPath('data.status', 'suspended');
    }

    public function test_tenant_status_must_be_active_or_suspended(): void
    {
        $this->makeTenant(['id' => 'shopfail', 'status' => 'active']);

        $this->putJson($this->url('tenants/shopfail/status'), ['status' => 'weird'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_plans_index_is_a_plain_data_list_with_counts(): void
    {
        Plan::create(['name' => 'Starter', 'slug' => 'starter', 'price' => 100, 'interval' => 'month']);

        $response = $this->getJson($this->url('plans'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonListKeys($response, [
            'id', 'name', 'slug', 'price', 'interval', 'limits', 'features',
            'is_active', 'created_at', 'updated_at', 'subscriptions_count',
        ]);
        // decimal:2 giữ dạng chuỗi.
        $response->assertJsonPath('data.0.price', '100.00');
        $response->assertJsonPath('data.0.subscriptions_count', 0);
    }

    public function test_plan_show_returns_the_plan_in_data(): void
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 200, 'interval' => 'month']);

        $this->getJson($this->url('plans/'.$plan->id))
            ->assertOk()
            ->assertJsonPath('data.slug', 'pro')
            ->assertJsonPath('data.subscriptions_count', 0);
    }

    public function test_plan_store_and_update_keep_their_bodies(): void
    {
        $created = $this->postJson($this->url('plans'), [
            'name' => 'Business',
            'price' => 500,
            'interval' => 'year',
        ])->assertCreated();

        $created->assertJsonPath('message', 'SaaS Plan created successfully.');
        $created->assertJsonPath('data.slug', 'business');

        $this->putJson($this->url('plans/'.$created->json('data.id')), ['price' => 600])
            ->assertOk()
            ->assertJsonPath('message', 'SaaS Plan updated successfully.')
            ->assertJsonPath('data.price', '600.00');
    }

    public function test_plan_destroy_keeps_the_message_only_body(): void
    {
        $plan = Plan::create(['name' => 'Temp', 'slug' => 'temp', 'price' => 10, 'interval' => 'month']);

        $this->deleteJson($this->url('plans/'.$plan->id))
            ->assertOk()
            ->assertExactJson(['message' => 'SaaS Plan deleted successfully.']);
    }

    public function test_users_index_is_paginated_and_keeps_tenant_pivot(): void
    {
        $response = $this->getJson($this->url('users'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, [
            'id', 'name', 'email', 'email_verified_at', 'created_at',
            'updated_at', 'is_super_admin', 'tenants',
        ]);
        // Không bao giờ được lộ password / remember_token.
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
    }

    public function test_toggle_super_admin_returns_the_user_in_data(): void
    {
        $target = User::factory()->create(['is_super_admin' => false]);

        $this->putJson($this->url('users/'.$target->id.'/super-admin'), [
            'is_super_admin' => true,
        ])->assertOk()
            ->assertJsonPath('message', 'User super admin status updated successfully.')
            ->assertJsonPath('data.is_super_admin', true);
    }

    public function test_cannot_revoke_your_own_super_admin_and_keeps_422(): void
    {
        $me = auth()->user();

        $this->putJson($this->url('users/'.$me->id.'/super-admin'), [
            'is_super_admin' => false,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'You cannot revoke your own Super Admin privilege.');
    }

    public function test_dashboard_is_a_single_data_object_with_named_groups(): void
    {
        $response = $this->getJson($this->url('dashboard'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, ['metrics', 'recent_tenants', 'plan_breakdown']);
        $response->assertJsonStructure([
            'data' => [
                'metrics' => [
                    'total_tenants', 'active_tenants', 'suspended_tenants',
                    'total_users', 'total_super_admins', 'total_plans', 'active_subscriptions',
                ],
            ],
        ]);
    }
}
