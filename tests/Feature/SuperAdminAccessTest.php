<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_requests_cannot_access_superadmin_endpoints(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $user = User::factory()->create(['is_super_admin' => false]);

        $this->getJson('/api/superadmin/dashboard')->assertUnauthorized();
        $this->putJson("/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
        ])->assertUnauthorized();
        $this->putJson("/api/superadmin/users/{$user->id}/super-admin", [
            'is_super_admin' => true,
        ])->assertUnauthorized();

        $this->assertSame('active', $tenant->fresh()->status);
        $this->assertFalse((bool) $user->fresh()->is_super_admin);
    }

    public function test_invalid_bearer_token_cannot_access_superadmin_endpoints(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $user = User::factory()->create(['is_super_admin' => false]);

        $this->withToken('invalid-token')
            ->getJson('/api/superadmin/dashboard')
            ->assertUnauthorized();

        $this->withToken('invalid-token')
            ->putJson("/api/superadmin/tenants/{$tenant->id}/status", [
                'status' => 'suspended',
            ])
            ->assertUnauthorized();

        $this->putJson("/api/superadmin/users/{$user->id}/super-admin", [
                'is_super_admin' => true,
            ])
            ->assertUnauthorized();

        $this->assertSame('active', $tenant->fresh()->status);
        $this->assertFalse((bool) $user->fresh()->is_super_admin);
    }

    public function test_regular_user_cannot_access_superadmin_api(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));

        Sanctum::actingAs($user);

        $this->getJson('/api/superadmin/dashboard')->assertForbidden();

        $this->putJson("/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
        ])->assertForbidden();

        $this->putJson("/api/superadmin/users/{$user->id}/super-admin", [
            'is_super_admin' => true,
        ])->assertForbidden();

        $this->assertSame('active', $tenant->fresh()->status);
        $this->assertFalse((bool) $user->fresh()->is_super_admin);
    }

    public function test_superadmin_can_access_superadmin_api(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->getJson('/api/superadmin/dashboard')->assertOk();
    }
}
