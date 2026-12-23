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

    public function test_api_guests_receive_json_without_login_redirect(): void
    {
        $endpoints = ['support-tickets', 'access-context'];
        $acceptHeaders = [
            'absent' => [],
            '*/*' => ['Accept' => '*/*'],
            'text/html' => ['Accept' => 'text/html'],
            'application/json' => ['Accept' => 'application/json'],
        ];

        foreach ($endpoints as $endpoint) {
            $url = 'http://platform.localhost/api/superadmin/'.$endpoint;

            foreach ($acceptHeaders as $headers) {
                $response = $this->get($url, $headers);

                $response->assertUnauthorized();
                $response->assertHeader('Content-Type', 'application/json');
                $response->assertHeaderMissing('Location');
                $response->assertJsonStructure(['message']);
            }
        }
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

    public function test_user_write_endpoints_enforce_super_admin_and_platform_host(): void
    {
        $platformAdmin = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_admin']);
        $target = User::factory()->create(['name' => 'Original Name']);

        Sanctum::actingAs($platformAdmin);

        $this->postJson('http://platform.localhost/api/superadmin/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@example.test',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ])->assertForbidden()->assertJsonPath('message', 'Forbidden: Super Admin access required.');
        $this->putJson('http://platform.localhost/api/superadmin/users/'.$target->id, [
            'name' => 'Escalated',
            'is_super_admin' => true,
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'blocked@example.test']);
        $this->assertSame('Original Name', $target->fresh()->name);
        $this->assertFalse((bool) $target->fresh()->is_super_admin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'permission.denied', 'status' => 'denied']);

        $super = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        Sanctum::actingAs($super);

        $this->postJson('http://localhost/api/superadmin/users', [])->assertNotFound();
    }
}
