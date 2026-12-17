<?php

namespace Tests\Feature;

use App\Models\App;
use App\Models\PlatformInvoice;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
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

    public function test_apps_and_user_write_endpoints_enforce_super_admin_and_platform_host(): void
    {
        $app = App::create([
            'name' => 'Protected App',
            'client_id' => 'protected-client',
            'client_secret' => 'protected-secret',
            'scopes' => null,
            'redirect_uri' => 'https://protected.example.test/callback',
            'is_active' => true,
        ]);
        $platformAdmin = User::factory()->create(['is_super_admin' => false, 'platform_role' => 'platform_admin']);
        $target = User::factory()->create(['name' => 'Original Name']);

        Sanctum::actingAs($platformAdmin);

        $this->getJson('http://platform.localhost/api/superadmin/apps')
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'apps.view');
        $this->getJson('http://platform.localhost/api/superadmin/apps/'.$app->id)
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'apps.view');
        $this->postJson('http://platform.localhost/api/superadmin/apps', [
            'name' => 'Blocked App',
            'client_id' => 'blocked-client',
            'client_secret' => 'blocked-secret',
            'redirect_uri' => 'https://blocked.example.test/callback',
        ])->assertForbidden()->assertJsonPath('required_permission', 'apps.manage');
        $this->putJson('http://platform.localhost/api/superadmin/apps/'.$app->id, ['name' => 'Changed'])
            ->assertForbidden();
        $this->deleteJson('http://platform.localhost/api/superadmin/apps/'.$app->id)
            ->assertForbidden();

        // platform_admin holds users.manage, but user writes stay super-admin only.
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

        $this->assertDatabaseMissing('apps', ['client_id' => 'blocked-client']);
        $this->assertDatabaseMissing('users', ['email' => 'blocked@example.test']);
        $this->assertSame('Original Name', $target->fresh()->name);
        $this->assertFalse((bool) $target->fresh()->is_super_admin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'permission.denied', 'status' => 'denied']);

        $permissions = $this->getJson('http://platform.localhost/api/superadmin/access-context')
            ->assertOk()
            ->json('data.permissions');
        $this->assertNotContains('apps.view', $permissions);
        $this->assertNotContains('apps.manage', $permissions);

        $super = User::factory()->create(['is_super_admin' => true, 'platform_role' => 'super_admin']);
        Sanctum::actingAs($super);

        $context = $this->getJson('http://platform.localhost/api/superadmin/access-context')->assertOk();
        $this->assertContains('apps.view', $context->json('data.permissions'));
        $this->assertContains('apps.manage', $context->json('data.permissions'));

        $this->getJson('http://platform.localhost/api/superadmin/apps/'.$app->id)
            ->assertOk()
            ->assertJsonPath('data.id', $app->id);

        $this->getJson('http://localhost/api/superadmin/apps')->assertNotFound();
        $this->postJson('http://localhost/api/superadmin/users', [])->assertNotFound();
    }

    public function test_legacy_web_pdf_route_is_removed_and_api_pdf_remains_protected(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['id' => 'pdflegacy', 'status' => 'active']));
        $invoice = PlatformInvoice::create([
            'tenant_id' => $tenant->id,
            'invoice_number' => 'LEGACY-PDF-1',
            'amount' => 100,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->assertFalse(Route::has('platform-invoices.pdf'));
        $this->assertFalse(Route::has('filament.superadmin.auth.login'));
        $this->assertFalse(class_exists('Filament\\Panel'));

        $this->get('http://platform.localhost/platform-invoices/'.$invoice->id.'/pdf')->assertNotFound();

        $apiUrl = 'http://platform.localhost/api/superadmin/invoices/'.$invoice->id.'/pdf';

        $this->getJson($apiUrl)->assertUnauthorized();

        $regular = User::factory()->create();
        Sanctum::actingAs($regular);
        $this->get($apiUrl)->assertForbidden();

        $super = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($super);
        $response = $this->get($apiUrl)->assertOk();

        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}
