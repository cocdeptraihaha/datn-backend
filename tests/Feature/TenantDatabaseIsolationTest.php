<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\SitePage\SitePageService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Tests\TestCase;

class TenantDatabaseIsolationTest extends TestCase
{
    private ?string $temporaryDatabaseDirectory = null;

    private ?string $originalDatabasePath = null;

    public function test_tenant_a_cannot_read_or_update_records_that_exist_only_in_tenant_b(): void
    {
        $tenantA = $this->createTenant('store-isolation-a');
        $tenantB = $this->createTenant('store-isolation-b');

        $tenantAPath = database_path($tenantA->database()->getName());
        $tenantBPath = database_path($tenantB->database()->getName());
        $this->assertFileExists($tenantAPath);
        $this->assertFileExists($tenantBPath);
        $this->assertNotSame(realpath($tenantAPath), realpath($tenantBPath));
        $this->assertPathIsWithinTemporaryDirectory($tenantAPath);
        $this->assertPathIsWithinTemporaryDirectory($tenantBPath);

        $owner = User::factory()->create();
        UserTenant::create([
            'user_id' => $owner->id,
            'tenant_id' => $tenantA->id,
            'role' => 'owner',
        ]);
        Sanctum::actingAs($owner);

        tenancy()->initialize($tenantA);
        $productA = Product::create([
            'name' => 'Tenant A public product',
            'slug' => 'tenant-a-public-product',
            'base_price' => 29.90,
            'is_active' => true,
        ]);
        $orderA = Order::create([
            'order_number' => 'TENANT-A-ISOLATION-001',
            'customer_name' => 'Tenant A customer',
            'customer_phone' => '0900000001',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => 29.90,
            'discount_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 29.90,
            'shipping_address' => ['city' => 'Test City'],
        ]);
        tenancy()->end();

        tenancy()->initialize($tenantA);
        SitePage::where('slug', 'home')->update([
            'published_data' => [
                'content' => [],
                'root' => [
                    'props' => [
                        'theme' => ['primary' => '#000000'],
                        'storefrontBanners' => [
                            [
                                'id' => 'tenant-a-banner',
                                'placement' => 'above-header',
                                'delay' => 0,
                                'content' => ['title' => 'Tenant A'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        tenancy()->end();

        tenancy()->initialize($tenantB);
        SitePage::where('slug', 'home')->update([
            'published_data' => [
                'content' => [],
                'root' => [
                    'props' => [
                        'theme' => ['primary' => '#ffffff'],
                        'storefrontBanners' => [],
                    ],
                ],
            ],
        ]);
        tenancy()->end();

        $service = app(SitePageService::class);
        tenancy()->initialize($tenantA);
        $appearanceA = $service->publishedStorefrontAppearance();
        tenancy()->end();

        tenancy()->initialize($tenantB);
        $appearanceB = $service->publishedStorefrontAppearance();
        tenancy()->end();

        $this->assertSame('tenant-a-banner', $appearanceA['banners'][0]['id'] ?? null);
        $this->assertSame('#000000', $appearanceA['theme']['primary'] ?? null);
        $this->assertSame([], $appearanceB['banners']);
        $this->assertSame('#ffffff', $appearanceB['theme']['primary'] ?? null);

        tenancy()->initialize($tenantB);
        $product = new Product([
            'name' => 'Tenant B private product',
            'slug' => 'tenant-b-private-product',
            'base_price' => 49.90,
            'is_active' => true,
        ]);
        $product->id = 900001;
        $product->save();
        $order = new Order([
            'order_number' => 'TENANT-B-ISOLATION-001',
            'customer_name' => 'Tenant B customer',
            'customer_phone' => '0900000000',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => 49.90,
            'discount_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 49.90,
            'shipping_address' => ['city' => 'Test City'],
        ]);
        $order->id = 900002;
        $order->save();
        $productId = $product->getKey();
        $orderId = $order->getKey();
        $this->assertNotNull($productId);
        $this->assertNotNull($orderId);
        $this->assertNotSame($productA->getKey(), $productId);
        $this->assertNotSame($orderA->getKey(), $orderId);
        $this->assertSame('open', $order->status);
        tenancy()->end();

        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson('/api/admin/products/'.$productA->getKey())->assertOk();
        $this->getJson('/api/admin/orders/'.$orderA->getKey())->assertOk();
        $this->getJson('/api/admin/products/'.$productId)->assertNotFound();
        $this->getJson('/api/admin/orders/'.$orderId)->assertNotFound();
        $this->putJson('/api/admin/orders/'.$orderId.'/status', [
            'status' => 'cancelled',
        ])->assertNotFound();

        tenancy()->initialize($tenantB);
        $this->assertSame('open', Order::findOrFail($orderId)->status);
        $this->assertSame('Tenant B private product', Product::findOrFail($productId)->name);
        tenancy()->end();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment(), 'This integration test must run in the testing environment.');

        $this->originalDatabasePath = app()->databasePath();
        $repoRoot = realpath(base_path('..'));
        $systemTemporaryDirectory = realpath(sys_get_temp_dir());
        $this->assertNotFalse($repoRoot, 'Could not resolve the repository path.');
        $this->assertNotFalse($systemTemporaryDirectory, 'Could not resolve the system temporary directory.');

        $directoryName = 'datn-tenant-isolation-'.bin2hex(random_bytes(8));
        $temporaryDirectory = $systemTemporaryDirectory.DIRECTORY_SEPARATOR.$directoryName;
        if (! mkdir($temporaryDirectory, 0700)) {
            $this->fail('Could not create an isolated temporary directory for SQLite databases.');
        }

        $this->temporaryDatabaseDirectory = $temporaryDirectory;

        try {
            $resolvedTemporaryDirectory = realpath($temporaryDirectory);
            $this->assertNotFalse($resolvedTemporaryDirectory);
            $this->assertFalse($this->pathIsWithin($resolvedTemporaryDirectory, $repoRoot), 'Temporary databases must stay outside the repository.');
            $this->temporaryDatabaseDirectory = $resolvedTemporaryDirectory;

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
                'tenancy.database.prefix' => 'isolated_',
                'tenancy.database.suffix' => '.sqlite',
                'tenancy.bootstrappers' => [
                    DatabaseTenancyBootstrapper::class,
                ],
            ]);

            $this->assertSame('sqlite', config('database.connections.sqlite.driver'));
            $centralDatabasePath = config('database.connections.sqlite.database');
            $this->assertPathIsWithinTemporaryDirectory($centralDatabasePath);
            DB::purge('sqlite');
            $this->artisan('migrate:fresh', [
                '--database' => 'sqlite',
                '--path' => base_path('database/migrations'),
                '--realpath' => true,
                '--force' => true,
            ])->assertSuccessful();
        } catch (\Throwable $exception) {
            DB::purge('tenant');
            DB::purge('sqlite');
            app()->useDatabasePath($this->originalDatabasePath);
            $this->removeTemporaryDatabaseDirectory();
            throw $exception;
        }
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

            if ($this->originalDatabasePath !== null) {
                app()->useDatabasePath($this->originalDatabasePath);
            }

            $this->removeTemporaryDatabaseDirectory();
            parent::tearDown();
        }
    }

    private function createTenant(string $domain): Tenant
    {
        $tenant = Tenant::create(['id' => $domain]);
        $tenant->domains()->create(['domain' => $domain.'.localhost']);

        return $tenant;
    }

    private function assertPathIsWithinTemporaryDirectory(string $path): void
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            $resolvedParent = realpath(dirname($path));
            $this->assertNotFalse($resolvedParent, 'Database path parent does not exist.');
            $resolvedPath = $resolvedParent.DIRECTORY_SEPARATOR.basename($path);
        }

        $this->assertTrue(
            $this->pathIsWithin($resolvedPath, $this->temporaryDatabaseDirectory),
            'Tenant SQLite database path escaped the isolated temporary directory.'
        );
    }

    private function pathIsWithin(string $path, string $directory): bool
    {
        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/').'/';
        $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        return str_starts_with(strtolower($normalizedPath), strtolower($normalizedDirectory));
    }

    private function removeTemporaryDatabaseDirectory(): void
    {
        if ($this->temporaryDatabaseDirectory === null || ! is_dir($this->temporaryDatabaseDirectory)) {
            return;
        }

        $repoRoot = realpath(base_path('..'));
        if ($repoRoot === false || $this->pathIsWithin($this->temporaryDatabaseDirectory, $repoRoot)) {
            throw new \RuntimeException('Refusing to remove a temporary database directory inside the repository.');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temporaryDatabaseDirectory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->temporaryDatabaseDirectory);
    }
}
