<?php

namespace Tests;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

abstract class TenantApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep tenant context resolution real while running tenant tables in the isolated test database.
        config(['tenancy.bootstrappers' => []]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);
    }

    protected function actingAsTenantRole(string $role = 'owner'): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'store-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => $role,
        ]);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        return [$tenant, $user, $domain];
    }

    protected function tenantUrl(string $domain, string $path): string
    {
        return 'http://'.$domain.'/api/'.$path;
    }

    protected function adminUrl(string $path): string
    {
        return 'http://'.config('tenancy.root_domain', 'localhost').'/api/'.$path;
    }
}
