<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Tenant\TenantPoolService;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Database\Models\Domain;
use Tests\TenantApiTestCase;

class StoreCreationPoolTest extends TenantApiTestCase
{
    public function test_store_is_claimed_from_the_pool(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $tenant = $this->poolTenant('samplepool001');

        $this->postJson('/api/auth/stores', [
            'store_id' => 'my-shop',
            'domain' => 'my-shop',
            'store_name' => 'Cửa hàng của tôi',
        ])
            ->assertCreated()
            ->assertJsonPath('data.id', $tenant->id)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('meta.store_url', 'http://my-shop.localhost');

        $tenant->refresh();

        $this->assertSame('active', $tenant->status);
        $this->assertSame('Cửa hàng của tôi', $tenant->store_name);
        $this->assertDatabaseHas('domains', [
            'domain' => 'my-shop.localhost',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('user_tenants', [
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'owner',
        ]);
        $this->assertSame(1, Tenant::query()->count());
    }

    public function test_domain_conflict_keeps_the_pool_tenant_available(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $tenant = $this->poolTenant('samplepool002');

        $existing = Tenant::withoutEvents(fn () => Tenant::create(['id' => 'existing-store', 'status' => 'active']));
        Domain::create(['domain' => 'taken.localhost', 'tenant_id' => $existing->id]);

        $this->postJson('/api/auth/stores', [
            'store_id' => 'taken',
            'domain' => 'taken',
            'store_name' => 'Cửa hàng trùng',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('domain');

        $this->assertSame('pool', $tenant->fresh()->status);
        $this->assertSame(0, UserTenant::query()->where('user_id', $user->id)->count());
        $this->assertSame(2, Tenant::query()->count());
    }

    public function test_claim_returns_null_when_the_pool_is_empty(): void
    {
        $user = User::factory()->create();

        $this->assertNull(app(TenantPoolService::class)->claim($user, 'empty-shop', 'Cửa hàng trống'));
        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, UserTenant::query()->count());
    }

    public function test_store_creation_requires_authentication(): void
    {
        $this->postJson('/api/auth/stores', [
            'store_id' => 'anonymous',
            'domain' => 'anonymous',
        ])->assertUnauthorized();
    }

    private function poolTenant(string $id): Tenant
    {
        return Tenant::withoutEvents(fn () => Tenant::create([
            'id' => $id,
            'status' => 'pool',
            'store_name' => 'Cửa hàng mẫu',
        ]));
    }
}
