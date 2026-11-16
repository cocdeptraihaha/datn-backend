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

        $this->getJson('http://platform.localhost/api/superadmin/dashboard')->assertUnauthorized();
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
        ])->assertUnauthorized();
        $this->putJson("http://platform.localhost/api/superadmin/users/{$user->id}/super-admin", [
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
            ->getJson('http://platform.localhost/api/superadmin/dashboard')
            ->assertUnauthorized();

        $this->withToken('invalid-token')
            ->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
                'status' => 'suspended',
            ])
            ->assertUnauthorized();

        $this->putJson("http://platform.localhost/api/superadmin/users/{$user->id}/super-admin", [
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

        $this->getJson('http://platform.localhost/api/superadmin/dashboard')->assertForbidden();

        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenant->id}/status", [
            'status' => 'suspended',
        ])->assertForbidden();

        $this->putJson("http://platform.localhost/api/superadmin/users/{$user->id}/super-admin", [
            'is_super_admin' => true,
        ])->assertForbidden();

        $this->assertSame('active', $tenant->fresh()->status);
        $this->assertFalse((bool) $user->fresh()->is_super_admin);
    }

    public function test_superadmin_can_access_superadmin_api(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->getJson('http://platform.localhost/api/superadmin/dashboard')->assertOk();
    }

    public function test_superadmin_api_is_only_available_on_the_platform_host(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $domain = 'platform-scope.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->getJson('http://localhost/api/superadmin/dashboard')->assertNotFound();
        $this->getJson('http://'.$domain.'/api/superadmin/dashboard')->assertNotFound();
    }
}
