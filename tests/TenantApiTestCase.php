<?php

namespace Tests;

use App\Models\Plan;
use App\Models\Subscription;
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

    /**
     * Tạo gói cước đang hoạt động cho tài khoản để vượt qua cổng yêu cầu
     * subscription khi tạo cửa hàng.
     */
    protected function giveActiveSubscription(User $user): Subscription
    {
        $plan = Plan::query()->firstOrCreate(
            ['slug' => 'test-starter'],
            [
                'name' => 'Test Starter',
                'price' => 250000.00,
                'interval' => 'month',
                'features' => [],
                'is_active' => true,
            ],
        );

        return Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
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
