<?php

namespace Tests\Feature\Contract;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MerchantStoreManagementContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owned_stores_can_be_listed_renamed_or_deleted_regardless_of_selected_store(): void
    {
        $owner = User::factory()->create();
        $owned = $this->store('owned-fixture', 'Cửa hàng của tôi');
        $staffed = $this->store('staff-fixture', 'Cửa hàng của người khác');
        $this->membership($owner, $owned, 'owner');
        $this->membership($owner, $staffed, 'staff');
        Sanctum::actingAs($owner);

        $this->getJson('/api/auth/stores', ['X-Tenant-Id' => $staffed->id])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $owned->id);

        $this->patchJson("/api/auth/stores/{$staffed->id}", ['name' => 'Tên mới'])->assertNotFound();
        $this->deleteJson("/api/auth/stores/{$staffed->id}", ['confirmation_name' => $staffed->store_name])->assertNotFound();
        $this->patchJson("/api/auth/stores/{$owned->id}", ['name' => '  Tên mới  '], ['X-Tenant-Id' => $staffed->id])
            ->assertOk()
            ->assertJsonPath('data.name', 'Tên mới')
            ->assertJsonPath('data.domain', 'owned-fixture.localhost');

        $this->assertSame('Tên mới', $owned->fresh()->store_name);
        $this->assertSame('Cửa hàng của người khác', $staffed->fresh()->store_name);
    }

    public function test_store_payload_prefers_current_root_subdomain_over_old_domain(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.central_domains' => ['tenantify.id.vn', 'platform.localhost', '127.0.0.1'],
        ]);

        $owner = User::factory()->create();
        $owned = $this->store('dual-fixture', 'Cửa hàng dual');
        $owned->domains()->create(['domain' => 'dual-fixture.tenantify.id.vn']);
        $this->membership($owner, $owned, 'owner');
        Sanctum::actingAs($owner);

        $this->getJson('http://tenantify.id.vn/api/auth/stores')
            ->assertOk()
            ->assertJsonPath('data.0.domain', 'dual-fixture.tenantify.id.vn');

        $this->patchJson('http://tenantify.id.vn/api/auth/stores/'.$owned->id, ['name' => 'Đổi tên'])
            ->assertOk()
            ->assertJsonPath('data.domain', 'dual-fixture.tenantify.id.vn');
    }

    public function test_confirmed_delete_removes_one_store_and_keeps_the_account_subscription(): void
    {
        $this->assertSame('sqlite', config('tenancy.database.central_connection'));
        $databasePath = tempnam(database_path(), 'store-delete-');
        $this->assertIsString($databasePath);

        try {
            $owner = User::factory()->create();
            $owned = $this->store('delete-fixture', 'Cửa hàng mẫu');
            $another = $this->store('other-fixture', 'Cửa hàng còn lại');
            $owned->setInternal('db_name', basename($databasePath));
            $owned->save();
            $this->membership($owner, $owned, 'owner');
            $this->membership($owner, $another, 'owner');
            $plan = Plan::create([
                'name' => 'Test plan',
                'slug' => 'test-plan',
                'price' => 5,
                'interval' => 'month',
                'is_active' => true,
            ]);
            $subscription = Subscription::create([
                'user_id' => $owner->id,
                'tenant_id' => $owned->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => now(),
                'ends_at' => now()->addMonth(),
            ]);
            Sanctum::actingAs($owner);

            $this->patchJson("/api/auth/stores/{$owned->id}", ['name' => 'Tên hiện tại'])->assertOk();
            $this->deleteJson("/api/auth/stores/{$owned->id}", ['confirmation_name' => $owned->store_name])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('confirmation_name');
            $this->assertFileExists($databasePath);

            $this->deleteJson("/api/auth/stores/{$owned->id}", ['confirmation_name' => 'Tên hiện tại'])
                ->assertNoContent();
            $this->assertDatabaseMissing('tenants', ['id' => $owned->id]);
            $this->assertDatabaseMissing('domains', ['domain' => 'delete-fixture.localhost']);
            $this->assertDatabaseHas('tenants', ['id' => $another->id]);
            $this->assertFileDoesNotExist($databasePath);
            $this->assertDatabaseHas('subscriptions', [
                'id' => $subscription->id,
                'tenant_id' => null,
                'user_id' => $owner->id,
                'status' => 'active',
            ]);
        } finally {
            if (is_file($databasePath)) {
                unlink($databasePath);
            }
        }
    }

    private function store(string $id, string $name): Tenant
    {
        $tenant = Tenant::withoutEvents(fn () => Tenant::create([
            'id' => $id,
            'status' => 'active',
            'store_name' => $name,
        ]));
        $tenant->domains()->create(['domain' => $id.'.localhost']);

        return $tenant;
    }

    private function membership(User $user, Tenant $tenant, string $role): void
    {
        UserTenant::create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'role' => $role]);
    }
}
