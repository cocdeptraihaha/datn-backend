<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_regular_user_cannot_access_super_admin_endpoints(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);
        $token = $user->createToken('regular_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/superadmin/dashboard');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Forbidden: Super Admin access required.');
    }

    public function test_super_admin_can_access_dashboard_metrics(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $token = $admin->createToken('admin_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/superadmin/dashboard');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'metrics' => [
                    'total_tenants',
                    'active_tenants',
                    'suspended_tenants',
                    'total_users',
                    'total_super_admins',
                    'total_plans',
                    'active_subscriptions',
                ],
                'recent_tenants',
                'plan_breakdown',
            ]);
    }

    public function test_super_admin_can_crud_saas_plans(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $token = $admin->createToken('admin_token')->plainTextToken;

        // 1. Create Plan
        $createRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/superadmin/plans', [
                'name' => 'Pro Tier',
                'price' => 49.99,
                'interval' => 'month',
                'limits' => ['max_products' => 500, 'max_storage_mb' => 5000],
                'features' => ['custom_domain', 'priority_support'],
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('plan.name', 'Pro Tier');

        $planId = $createRes->json('plan.id');

        // 2. List Plans
        $listRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/superadmin/plans');
        $listRes->assertStatus(200);

        // 3. Update Plan
        $updateRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson("/api/superadmin/plans/{$planId}", [
                'name' => 'Pro Tier Updated',
                'price' => 59.99,
            ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('plan.name', 'Pro Tier Updated');

        // 4. Delete Plan
        $delRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson("/api/superadmin/plans/{$planId}");
        $delRes->assertStatus(200);
    }

    public function test_super_admin_can_toggle_tenant_status_and_assign_subscription(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $token = $admin->createToken('admin_token')->plainTextToken;

        $tenantId = 'saas-shop-' . uniqid();
        $tenant = Tenant::create(['id' => $tenantId, 'status' => 'active']);
        $tenant->domains()->create(['domain' => "{$tenantId}.localhost"]);

        $plan = Plan::create([
            'name' => 'Starter Plan',
            'slug' => 'starter-' . uniqid(),
            'price' => 19.00,
            'interval' => 'month',
        ]);

        // 1. Suspend Tenant
        $statusRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson("/api/superadmin/tenants/{$tenantId}/status", [
                'status' => 'suspended',
            ]);
        $statusRes->assertStatus(200)
            ->assertJsonPath('tenant.status', 'suspended');

        // 2. Assign Subscription
        $subRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/superadmin/tenants/{$tenantId}/subscription", [
                'plan_id' => $plan->id,
                'status' => 'active',
            ]);
        $subRes->assertStatus(200)
            ->assertJsonPath('subscription.plan_id', $plan->id);

        $this->assertDatabaseHas('subscriptions', [
            'tenant_id' => $tenantId,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $tenant->delete();
    }
}
