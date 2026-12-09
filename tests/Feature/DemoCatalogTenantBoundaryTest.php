<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Tests\TestCase;

class DemoCatalogTenantBoundaryTest extends TestCase
{
    private ?string $temporaryDatabaseDirectory = null;

    private ?string $originalDatabasePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment(), 'This integration test must run in the testing environment.');

        if (! is_file(DemoCatalogSeeder::dataPath())) {
            $this->markTestSkipped('database/seeders/data/demo-catalog.json is owned by the OpenCode data task and is not present.');
        }

        $this->originalDatabasePath = app()->databasePath();
        $repoRoot = realpath(base_path('..'));
        $systemTemporaryDirectory = realpath(sys_get_temp_dir());
        $this->assertNotFalse($repoRoot, 'Could not resolve the repository path.');
        $this->assertNotFalse($systemTemporaryDirectory, 'Could not resolve the system temporary directory.');

        $temporaryDirectory = $systemTemporaryDirectory.DIRECTORY_SEPARATOR.'datn-demo-catalog-'.bin2hex(random_bytes(8));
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

    public function test_each_profile_only_reaches_its_explicit_tenant_and_a_rerun_keeps_edits(): void
    {
        $tenantA = Tenant::create(['id' => 'demo-bep-a']);
        $tenantB = Tenant::create(['id' => 'demo-goc-b']);

        $this->assertSame(0, Artisan::call('demo-catalog:seed', ['tenant' => $tenantA->id, 'profile' => 'bep-nha']), Artisan::output());
        $this->assertSame(0, Artisan::call('demo-catalog:seed', ['tenant' => $tenantB->id, 'profile' => 'goc-so']), Artisan::output());

        tenancy()->initialize($tenantA);
        $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, Product::query()->where('slug', 'like', 'demo-bep-nha-%')->count());
        $this->assertSame(0, Product::query()->where('slug', 'like', 'demo-goc-so-%')->count());
        $this->assertSame(1, Product::query()->where('slug', 'san-pham-mau')->count());
        $editedProduct = Product::query()->where('slug', 'like', 'demo-bep-nha-%')->orderBy('id')->firstOrFail();
        $editedProduct->update(['name' => 'Tên chỉnh tay']);
        tenancy()->end();

        tenancy()->initialize($tenantB);
        $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, Product::query()->where('slug', 'like', 'demo-goc-so-%')->count());
        $this->assertSame(0, Product::query()->where('slug', 'like', 'demo-bep-nha-%')->count());
        $this->assertSame(1, Product::query()->where('slug', 'san-pham-mau')->count());
        tenancy()->end();

        $this->artisan('demo-catalog:seed', ['tenant' => $tenantA->id, 'profile' => 'bep-nha'])->assertSuccessful();

        tenancy()->initialize($tenantA);
        $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, Product::query()->where('slug', 'like', 'demo-bep-nha-%')->count());
        $this->assertSame('Tên chỉnh tay', Product::query()->whereKey($editedProduct->getKey())->value('name'));
        tenancy()->end();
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
