<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Tests\TestCase;

class StoreCreationFallbackTest extends TestCase
{
    private string $temporaryDatabaseDirectory;

    private string $originalDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDatabasePath = app()->databasePath();
        $this->temporaryDatabaseDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'datn-pool-fallback-'.bin2hex(random_bytes(8));
        mkdir($this->temporaryDatabaseDirectory, 0700);

        app()->useDatabasePath($this->temporaryDatabaseDirectory);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'url' => null,
                'database' => $this->temporaryDatabaseDirectory.DIRECTORY_SEPARATOR.'central-testing.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'tenancy.database.central_connection' => 'sqlite',
            'tenancy.database.template_tenant_connection' => 'sqlite',
            'tenancy.database.prefix' => 'pool_',
            'tenancy.database.suffix' => '.sqlite',
            'tenancy.bootstrappers' => [
                DatabaseTenancyBootstrapper::class,
            ],
        ]);

        DB::purge('sqlite');
        $this->artisan('migrate:fresh', [
            '--database' => 'sqlite',
            '--path' => base_path('database/migrations'),
            '--realpath' => true,
            '--force' => true,
        ])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        } finally {
            DB::purge('tenant');
            DB::purge('sqlite');
            app()->useDatabasePath($this->originalDatabasePath);
            $this->removeTemporaryDatabaseDirectory();
            parent::tearDown();
        }
    }

    public function test_store_creation_falls_back_to_a_fresh_seeded_tenant_when_the_pool_is_empty(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $plan = Plan::create([
            'name' => 'Test Starter',
            'slug' => 'test-starter',
            'price' => 250000.00,
            'interval' => 'month',
            'is_active' => true,
        ]);

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        config(['app.frontend_url' => 'http://localhost:3000']);

        $this->postJson('/api/auth/stores', [
            'store_id' => 'fallback-shop',
            'domain' => 'fallback-shop',
            'store_name' => 'Cửa hàng fallback',
        ])
            ->assertCreated()
            ->assertJsonPath('data.id', 'fallback-shop')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('meta.store_url', 'http://fallback-shop.localhost:3000');

        $tenant = Tenant::query()->findOrFail('fallback-shop');
        $this->assertSame('active', $tenant->status);
        $this->assertSame('Cửa hàng fallback', $tenant->store_name);
        $this->assertDatabaseHas('domains', [
            'domain' => 'fallback-shop.localhost',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('user_tenants', [
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'owner',
        ]);

        tenancy()->initialize($tenant);

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(6, SitePage::query()->count());
    }

    private function removeTemporaryDatabaseDirectory(): void
    {
        if (! is_dir($this->temporaryDatabaseDirectory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temporaryDatabaseDirectory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->temporaryDatabaseDirectory);
    }
}
