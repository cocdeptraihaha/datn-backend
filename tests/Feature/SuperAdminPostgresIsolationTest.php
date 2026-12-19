<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantStatusHistory;
use App\Models\User;
use App\Models\UserTenant;
use App\Tenancy\DatabaseTenancyBootstrapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PDO;
use RuntimeException;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Tests\TestCase;
use Throwable;

class SuperAdminPostgresIsolationTest extends TestCase
{
    private ?string $clusterDir = null;

    private ?string $dataDir = null;

    private ?string $logFile = null;

    private ?string $pgBin = null;

    private ?int $port = null;

    private ?string $username = null;

    private ?string $password = null;

    private ?string $database = null;

    private ?string $centralConnection = null;

    private bool $clusterStarted = false;

    private bool $booted = false;

    private ?array $originalConfig = null;

    protected function setUp(): void
    {
        if ($this->envValue('TENANTIFY_PG_ISOLATION') !== '1') {
            $this->markTestSkipped('Opt-in PostgreSQL isolation test: set TENANTIFY_PG_ISOLATION=1 to run a disposable PostgreSQL 16+ cluster.');
        }

        parent::setUp();
        $this->booted = true;

        if (! app()->environment('testing')) {
            $this->markTestSkipped('Disposable PostgreSQL isolation test only runs with APP_ENV=testing.');
        }

        $this->sanitizeLibpqEnvironment();
        $this->originalConfig = [
            'database' => config('database'),
            'tenancy' => config('tenancy'),
            'cache.default' => config('cache.default'),
            'queue.default' => config('queue.default'),
            'mail.default' => config('mail.default'),
            'session.driver' => config('session.driver'),
            'broadcasting.default' => config('broadcasting.default'),
        ];

        try {
            $this->startDisposablePostgres();
            $this->configureIsolatedDatabase();
            $this->artisanOrFail('migrate:fresh', ['--database' => $this->centralConnection, '--force' => true], 'Central fresh migration');
            $this->enablePgvectorInDisposableDatabase();
        } catch (Throwable $exception) {
            $errors = $this->cleanup();
            $message = $exception->getMessage();
            if ($errors !== []) {
                $message .= ' Cleanup errors: '.implode('; ', $errors);
            }
            throw new RuntimeException($message, 0, $exception);
        }
    }

    protected function tearDown(): void
    {
        if (! $this->booted) {
            return;
        }

        $errors = $this->cleanup();
        try {
            parent::tearDown();
        } finally {
            $this->booted = false;
            if ($errors !== []) {
                throw new RuntimeException('Disposable PostgreSQL cleanup failed: '.implode('; ', $errors));
            }
        }
    }

    public function test_two_tenant_schemas_block_cross_access_and_same_owner_lifecycle_stays_scoped(): void
    {
        [$tenantA, $tenantB, $owner] = $this->prepareIsolatedTenants();

        $this->assertSame('tenant'.$tenantA->id, $tenantA->database()->getName());
        $this->assertSame('tenant'.$tenantB->id, $tenantB->database()->getName());
        $this->assertNotSame($tenantA->database()->getName(), $tenantB->database()->getName());
        $this->assertSame($this->centralConnection, $tenantA->getConnectionName());
        $this->assertSame($this->centralConnection, $tenantB->getConnectionName());
        $this->assertTrue($this->samePath((string) DB::selectOne("select current_setting('data_directory') as dir")->dir, (string) $this->dataDir));
        foreach ([$tenantA, $tenantB] as $tenant) {
            $this->assertSame($tenant->database()->getName(), $tenant->run(fn () => DB::selectOne('select current_schema() as schema')->schema));
        }

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $apiProductAId = (int) $this->postJson('http://localhost/api/admin/products', [
            'name' => 'Sản phẩm API A',
            'base_price' => 99000,
            'variants' => [['sku' => 'ISO-API-A', 'price' => 99000]],
        ])->assertCreated()->json('data.id');
        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $apiProductBId = (int) $this->postJson('http://localhost/api/admin/products', [
            'name' => 'Sản phẩm API B',
            'base_price' => 109000,
            'variants' => [['sku' => 'ISO-API-B', 'price' => 109000]],
        ])->assertCreated()->json('data.id');

        foreach ([
            [$tenantA, ['Sản phẩm A', 'Sản phẩm API A'], ['Sản phẩm B', 'Sản phẩm API B']],
            [$tenantB, ['Sản phẩm B', 'Sản phẩm API B'], ['Sản phẩm A', 'Sản phẩm API A']],
        ] as [$tenant, $expected, $foreign]) {
            $this->withHeader('X-Tenant-Id', $tenant->id);
            $names = collect($this->getJson('http://localhost/api/admin/products?per_page=50')->assertOk()->json('data'))->pluck('name')->all();
            foreach ($expected as $name) {
                $this->assertContains($name, $names);
            }
            foreach ($foreign as $name) {
                $this->assertNotContains($name, $names);
            }
        }

        $beforeA = $this->productSnapshot($tenantA);
        $beforeB = $this->productSnapshot($tenantB);

        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson("http://localhost/api/admin/products/{$apiProductAId}")->assertOk()->assertJsonPath('data.name', 'Sản phẩm API A');
        $this->getJson('http://localhost/api/admin/products/910002')->assertNotFound();
        $this->putJson('http://localhost/api/admin/products/910002', ['name' => 'Ghi trái phép A->B'])->assertNotFound();
        $this->deleteJson('http://localhost/api/admin/products/910002')->assertNotFound();
        $this->postJson('http://localhost/api/admin/products/910002/variants', ['sku' => 'ISO-BAD-A', 'price' => 1000])->assertNotFound();

        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $this->getJson("http://localhost/api/admin/products/{$apiProductBId}")->assertOk()->assertJsonPath('data.name', 'Sản phẩm API B');
        $this->getJson('http://localhost/api/admin/products/910001')->assertNotFound();
        $this->putJson('http://localhost/api/admin/products/910001', ['name' => 'Ghi trái phép B->A'])->assertNotFound();
        $this->deleteJson('http://localhost/api/admin/products/910001')->assertNotFound();
        $this->postJson('http://localhost/api/admin/products/910001/variants', ['sku' => 'ISO-BAD-B', 'price' => 1000])->assertNotFound();

        $tenantA->run(function () use ($apiProductAId) {
            $this->assertSame(0, DB::table('products')->where('id', 910002)->update(['name' => 'Ghi DB trái phép A->B']));
            $this->assertSame(0, DB::table('products')->where('id', 910002)->delete());
            $this->assertNotNull(DB::table('products')->where('id', 910001)->first());
            $this->assertNotNull(DB::table('products')->where('id', $apiProductAId)->first());
            $this->assertNull(DB::table('products')->where('id', 910002)->first());
        });
        $tenantB->run(function () use ($apiProductBId) {
            $this->assertSame(0, DB::table('products')->where('id', 910001)->update(['name' => 'Ghi DB trái phép B->A']));
            $this->assertSame(0, DB::table('products')->where('id', 910001)->delete());
            $this->assertNotNull(DB::table('products')->where('id', 910002)->first());
            $this->assertNotNull(DB::table('products')->where('id', $apiProductBId)->first());
            $this->assertNull(DB::table('products')->where('id', 910001)->first());
        });

        $this->getJson('http://shop-a.localhost/api/products/san-pham-a')->assertOk()->assertJsonPath('data.name', 'Sản phẩm A');
        $this->getJson('http://shop-a.localhost/api/products/san-pham-b')->assertNotFound();
        $this->getJson('http://shop-a.localhost/api/products/910002')->assertNotFound();
        $this->getJson('http://shop-b.localhost/api/products/san-pham-b')->assertOk()->assertJsonPath('data.name', 'Sản phẩm B');
        $this->getJson('http://shop-b.localhost/api/products/san-pham-a')->assertNotFound();
        $this->getJson('http://shop-b.localhost/api/products/910001')->assertNotFound();
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->assertSame($beforeA, $this->productSnapshot($tenantA));
        $this->assertSame($beforeB, $this->productSnapshot($tenantB));
        $tenantA->run(fn () => $this->assertSame(2, DB::table('products')->count()));
        $tenantB->run(fn () => $this->assertSame(2, DB::table('products')->count()));

        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 100000, 'interval' => 'month']);
        $basic = Plan::create(['name' => 'Basic', 'slug' => 'basic', 'price' => 50000, 'interval' => 'month']);

        Sanctum::actingAs($superadmin);
        $subAResponse = $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/subscription", [
            'plan_id' => $pro->id,
            'status' => 'active',
            'idempotency_key' => 'iso-sub-a1',
            'reason' => 'Gán gói Pro cho shop A',
        ])->assertOk()->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.plan.slug', 'pro');
        $subAId = (int) $subAResponse->json('data.id');

        $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/subscription", [
            'plan_id' => $pro->id,
            'status' => 'active',
            'idempotency_key' => 'iso-sub-a1',
        ])->assertOk()->assertJsonPath('data.id', $subAId);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenantA->id)->count());

        $subBId = (int) $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantB->id}/subscription", [
            'plan_id' => $basic->id,
            'status' => 'active',
            'idempotency_key' => 'iso-sub-b1',
            'reason' => 'Gán gói Basic cho shop B',
        ])->assertOk()->assertJsonPath('data.tenant_id', $tenantB->id)
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.plan.slug', 'basic')->json('data.id');

        $activeAId = (int) $this->postJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/subscription", [
            'plan_id' => $basic->id,
            'status' => 'active',
            'idempotency_key' => 'iso-sub-a2',
            'reason' => 'Đổi gói shop A',
        ])->assertOk()->assertJsonPath('data.plan.slug', 'basic')->json('data.id');
        $this->assertNotSame($subAId, $activeAId);
        $this->assertSame('cancelled', Subscription::query()->findOrFail($subAId)->status);
        $this->assertSame(1, Subscription::query()->where('tenant_id', $tenantA->id)->where('status', 'active')->count());
        $this->assertSame(0, Subscription::query()->where('tenant_id', $tenantA->id)->where('status', 'active')->where('plan_id', $pro->id)->count());
        $stillB = Subscription::query()->findOrFail($subBId);
        $this->assertSame('active', $stillB->status);
        $this->assertSame($basic->id, $stillB->plan_id);
        $this->assertSame($owner->id, $stillB->user_id);
        $this->assertSame(2, Subscription::query()->where('user_id', $owner->id)->where('status', 'active')->count());

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson('http://localhost/api/admin/subscription')->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.subscription.id', $activeAId)
            ->assertJsonPath('data.subscription.plan.slug', 'basic');
        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $this->getJson('http://localhost/api/admin/subscription')->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.subscription.id', $subBId)
            ->assertJsonPath('data.subscription.plan.slug', 'basic');

        $snapshotA = $this->productSnapshot($tenantA);
        $reason = 'Tạm dừng shop A để kiểm chứng cách ly PostgreSQL';

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/status", [
            'status' => 'suspended',
            'reason' => $reason,
        ])->assertOk()->assertJsonPath('data.status', 'suspended');
        $tenantA->refresh();
        $tenantB->refresh();
        $this->assertSame('suspended', $tenantA->status);
        $this->assertNotNull($tenantA->suspended_at);
        $this->assertSame($reason, $tenantA->suspension_reason);
        $this->assertSame($superadmin->id, (int) $tenantA->suspended_by);
        $this->assertSame('active', $tenantB->status);
        $this->assertNull($tenantB->suspended_at);
        $this->assertSame(1, TenantStatusHistory::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(0, TenantStatusHistory::query()->where('tenant_id', $tenantB->id)->count());

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson('http://localhost/api/admin/access-context')->assertOk()
            ->assertJsonPath('data.tenant_status', 'suspended')
            ->assertJsonPath('data.suspension_reason', $reason)
            ->assertJsonPath('data.can_write', false);
        $this->getJson('http://localhost/api/admin/products/910001')->assertOk()->assertJsonPath('data.name', 'Sản phẩm A');
        $this->postJson('http://localhost/api/admin/products', [
            'name' => 'Không được tạo khi tạm dừng',
            'base_price' => 50000,
            'variants' => [['sku' => 'ISO-A-BLOCKED', 'price' => 50000]],
        ])->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');
        $this->postJson('http://localhost/api/admin/support-tickets', [
            'subject' => 'Cần hỗ trợ mở lại shop A',
            'body' => 'Shop A đang bị tạm dừng.',
        ])->assertCreated()->assertJsonPath('data.status', 'open');
        $this->postJson('http://shop-a.localhost/api/checkout/quote', ['session_id' => 'iso-a-cart'])->assertStatus(423)->assertJsonPath('code', 'tenant_suspended');
        $this->getJson('http://shop-a.localhost/api/products')->assertOk();

        $this->postJson('http://shop-b.localhost/api/checkout/quote', ['session_id' => 'iso-b-cart'])->assertStatus(422);
        $this->getJson('http://shop-b.localhost/api/products')->assertOk();
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->withHeader('X-Tenant-Id', $tenantB->id);
        $contextB = $this->getJson('http://localhost/api/admin/access-context')->assertOk();
        $contextB->assertJsonPath('data.tenant', $tenantB->id);
        $this->assertArrayNotHasKey('tenant_status', $contextB->json('data'));
        $this->assertArrayNotHasKey('can_write', $contextB->json('data'));
        $this->postJson('http://localhost/api/admin/products', [
            'name' => 'Sản phẩm B sau khi A tạm dừng',
            'base_price' => 88000,
            'variants' => [['sku' => 'ISO-B-ACTIVE', 'price' => 88000]],
        ])->assertCreated();
        $this->assertSame($snapshotA, $this->productSnapshot($tenantA));
        $tenantB->run(fn () => $this->assertSame('Sản phẩm B', DB::table('products')->where('id', 910002)->value('name')));
        $this->assertSame('active', Subscription::query()->findOrFail($activeAId)->status);
        $this->assertSame('active', Subscription::query()->findOrFail($subBId)->status);

        Sanctum::actingAs($superadmin);
        $this->putJson("http://platform.localhost/api/superadmin/tenants/{$tenantA->id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $tenantA->refresh();
        $tenantB->refresh();
        $this->assertSame('active', $tenantA->status);
        $this->assertNull($tenantA->suspended_at);
        $this->assertSame('active', $tenantB->status);
        $this->assertSame(2, TenantStatusHistory::query()->where('tenant_id', $tenantA->id)->count());

        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->postJson('http://localhost/api/admin/products', [
            'name' => 'Sản phẩm A sau mở khóa',
            'base_price' => 77000,
            'variants' => [['sku' => 'ISO-A-REOPEN', 'price' => 77000]],
        ])->assertCreated();
        $this->assertSame('Sản phẩm A', $tenantA->run(fn () => DB::table('products')->where('id', 910001)->value('name')));
        $this->assertSame(1, UserTenant::query()->where('tenant_id', $tenantB->id)->where('role', 'owner')->count());
    }

    private function prepareIsolatedTenants(): array
    {
        $owner = User::factory()->create();
        $tenantA = $this->createTenant('shop-a', 'Cửa hàng A', 'shop-a.localhost', $owner);
        $tenantB = $this->createTenant('shop-b', 'Cửa hàng B', 'shop-b.localhost', $owner);
        $this->seedProduct($tenantA, 910001, 'Sản phẩm A', 'san-pham-a', 120000);
        $this->seedProduct($tenantB, 910002, 'Sản phẩm B', 'san-pham-b', 150000);

        return [$tenantA, $tenantB, $owner];
    }

    private function createTenant(string $id, string $storeName, string $domain, User $owner): Tenant
    {
        $tenant = Event::fakeFor(fn () => Tenant::create(['id' => $id, 'status' => 'active', 'store_name' => $storeName]));
        app()->call([new CreateDatabase($tenant), 'handle']);
        $tenant->domains()->create(['domain' => $domain]);
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        $this->artisanOrFail('tenants:migrate', ['--tenants' => [$tenant->id]], 'Tenant migration for '.$id);

        return $tenant->fresh();
    }

    private function seedProduct(Tenant $tenant, int $id, string $name, string $slug, float $price): void
    {
        $tenant->run(function () use ($id, $name, $slug, $price) {
            $product = new Product(['name' => $name, 'slug' => $slug, 'base_price' => $price, 'is_active' => true]);
            $product->id = $id;
            $product->save();
        });
    }

    private function productSnapshot(Tenant $tenant): array
    {
        return $tenant->run(fn () => Product::query()->orderBy('id')->get(['id', 'name', 'slug', 'base_price'])
            ->map(fn (Product $product) => [$product->id, $product->name, $product->slug, (string) $product->base_price])
            ->all());
    }

    private function startDisposablePostgres(): void
    {
        $temp = realpath(sys_get_temp_dir());
        if ($temp === false) {
            throw new RuntimeException('Could not resolve the system temporary directory.');
        }
        $this->pgBin = $this->resolvePgBin();
        $dir = $temp.DIRECTORY_SEPARATOR.'datn-pg-isolation-'.bin2hex(random_bytes(8));
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('Could not create disposable PostgreSQL directory.');
        }
        $this->clusterDir = realpath($dir) ?: $dir;
        $this->assertOutsideRepository($this->clusterDir);
        $this->dataDir = $this->clusterDir.DIRECTORY_SEPARATOR.'data';
        $this->logFile = $this->clusterDir.DIRECTORY_SEPARATOR.'postgres.log';
        $this->port = $this->reserveLoopbackPort();
        $this->username = 'iso_'.bin2hex(random_bytes(4));
        $this->password = bin2hex(random_bytes(16));
        $this->database = 'tenantify_iso_'.bin2hex(random_bytes(4));

        $pwFile = $this->clusterDir.DIRECTORY_SEPARATOR.'pwfile';
        if (file_put_contents($pwFile, $this->password) === false) {
            throw new RuntimeException('Could not write disposable PostgreSQL password file.');
        }
        @chmod($pwFile, 0600);

        try {
            $result = $this->runProcess([
                $this->pgBinary('initdb'), '-D', $this->dataDir, '-U', $this->username,
                '--pwfile='.$pwFile, '--auth-host=scram-sha-256', '--auth-local=trust', '-E', 'UTF8', '--no-locale',
            ]);
        } finally {
            if (is_file($pwFile)) {
                @unlink($pwFile);
            }
        }
        if ($result['code'] !== 0) {
            throw new RuntimeException('initdb failed (exit '.$result['code'].'): '.$this->processOutput($result));
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $configFile = $this->dataDir.DIRECTORY_SEPARATOR.'postgresql.conf';
            $setting = PHP_EOL."unix_socket_directories = ''".PHP_EOL;
            $written = file_put_contents($configFile, $setting, FILE_APPEND | LOCK_EX);
            if ($written !== strlen($setting)) {
                throw new RuntimeException('Could not append unix_socket_directories to '.$configFile.'.');
            }
            $contents = file_get_contents($configFile);
            if ($contents === false || ! str_contains($contents, $setting)) {
                throw new RuntimeException('unix_socket_directories was not written to '.$configFile.'.');
            }
        }

        $result = $this->runProcess([
            $this->pgBinary('pg_ctl'), '-D', $this->dataDir, '-l', $this->logFile,
            '-o', '-p '.$this->port.' -h 127.0.0.1', '-w', '-t', '60', 'start',
        ]);
        if ($result['code'] !== 0) {
            throw new RuntimeException('pg_ctl start failed (exit '.$result['code'].'): '.$this->processOutput($result).$this->logTail());
        }
        $this->clusterStarted = true;

        $pdo = $this->pdo('postgres');
        $version = (int) $pdo->query("select current_setting('server_version_num')")->fetchColumn();
        if ($version < 160000) {
            throw new RuntimeException('Expected PostgreSQL 16 or newer disposable cluster, got server_version_num '.$version);
        }
        if (! $this->samePath((string) $pdo->query("select current_setting('data_directory')")->fetchColumn(), (string) $this->dataDir)) {
            throw new RuntimeException('Connected PostgreSQL data_directory is not the disposable cluster.');
        }
        $pdo->exec('CREATE DATABASE "'.$this->database.'" TEMPLATE template0 ENCODING \'UTF8\'');
        $pdo = null;
    }

    private function configureIsolatedDatabase(): void
    {
        $this->centralConnection = 'tenantify_pg_iso_'.bin2hex(random_bytes(4));
        $connection = [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => $this->port,
            'database' => $this->database, 'username' => $this->username, 'password' => $this->password,
            'charset' => 'utf8', 'prefix' => '', 'prefix_indexes' => true, 'search_path' => 'public',
            'sslmode' => 'disable', 'options' => [],
        ];
        config([
            'database.connections' => [$this->centralConnection => $connection],
            'database.default' => $this->centralConnection,
            'tenancy.database.central_connection' => $this->centralConnection,
            'tenancy.database.template_tenant_connection' => $this->centralConnection,
            'tenancy.database.prefix' => 'tenant',
            'tenancy.database.suffix' => '',
            'tenancy.database.schema_check' => 'never',
            'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.central_domains' => ['localhost', 'platform.localhost', '127.0.0.1'],
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'session.driver' => 'array',
            'broadcasting.default' => 'null',
        ]);
        DB::purge($this->centralConnection);
        DB::setDefaultConnection($this->centralConnection);
    }

    private function enablePgvectorInDisposableDatabase(): void
    {
        $connection = DB::connection((string) $this->centralConnection);

        try {
            $connection->statement('CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public');
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Could not enable pgvector in the disposable PostgreSQL database: '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        $extension = $connection->selectOne(
            'SELECT e.extversion AS version, n.nspname AS schema
             FROM pg_extension e
             JOIN pg_namespace n ON n.oid = e.extnamespace
             WHERE e.extname = ?',
            ['vector'],
        );
        $type = $connection->selectOne("SELECT to_regtype('public.vector') AS type");

        $this->assertNotNull($extension, 'pgvector extension must be installed in the disposable PostgreSQL database.');
        $this->assertSame('public', $extension->schema);
        $this->assertNotSame('', (string) $extension->version);
        $this->assertNotNull($type === null ? null : $type->type, 'public.vector must be available in the disposable PostgreSQL database.');
    }

    private function resolvePgBin(): string
    {
        $override = $this->envValue('TENANTIFY_PG_ISOLATION_BIN');
        $candidates = array_filter([
            $override,
            PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files\\PostgreSQL\\18\\bin' : null,
            '/usr/lib/postgresql/18/bin',
            '/usr/lib/postgresql/16/bin',
        ]);
        foreach ($candidates as $candidate) {
            $bin = rtrim($candidate, '\\/');
            foreach (['', '.exe'] as $suffix) {
                if (is_file($bin.DIRECTORY_SEPARATOR.'initdb'.$suffix) && is_file($bin.DIRECTORY_SEPARATOR.'pg_ctl'.$suffix)) {
                    return $bin;
                }
            }
        }
        throw new RuntimeException('PostgreSQL initdb/pg_ctl not found. Set TENANTIFY_PG_ISOLATION_BIN.');
    }

    private function pgBinary(string $name): string
    {
        foreach ([$name, $name.'.exe'] as $candidate) {
            $path = (string) $this->pgBin.DIRECTORY_SEPARATOR.$candidate;
            if (is_file($path)) {
                return $path;
            }
        }
        throw new RuntimeException('PostgreSQL binary not found: '.$name);
    }

    private function reserveLoopbackPort(): int
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new RuntimeException('Could not reserve a free loopback port: '.$errstr);
        }
        $name = stream_socket_get_name($server, false);
        fclose($server);
        $port = is_string($name) && str_contains($name, ':') ? (int) substr($name, strrpos($name, ':') + 1) : 0;
        if ($port < 1024 || $port > 65535) {
            throw new RuntimeException('Reserved loopback port is invalid: '.$port);
        }

        return $port;
    }

    private function pdo(string $database): PDO
    {
        $dsn = sprintf('pgsql:host=127.0.0.1;port=%d;dbname=%s;sslmode=disable;connect_timeout=10', (int) $this->port, $database);

        return new PDO($dsn, (string) $this->username, (string) $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function artisanOrFail(string $command, array $parameters, string $context): string
    {
        try {
            $exitCode = Artisan::call($command, $parameters);
        } catch (Throwable $exception) {
            $output = trim(Artisan::output());
            throw new RuntimeException($context.' threw: '.$exception->getMessage().($output !== '' ? "\n".$output : ''), 0, $exception);
        }
        $output = Artisan::output();
        if ($exitCode !== 0) {
            throw new RuntimeException($context.' failed (exit '.$exitCode.'): '.trim($output));
        }

        return $output;
    }

    private function runProcess(array $command): array
    {
        $base = ($this->clusterDir ?? sys_get_temp_dir()).DIRECTORY_SEPARATOR.'proc-'.bin2hex(random_bytes(4));
        $outFile = $base.'.out';
        $errFile = $base.'.err';
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            $this->clusterDir ?? base_path(),
            $this->cleanProcessEnv()
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start process: '.$command[0]);
        }
        fclose($pipes[0]);

        $exitCode = -1;
        $deadline = microtime(true) + 90;
        while (true) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                @unlink($outFile);
                @unlink($errFile);
                throw new RuntimeException('Process timed out: '.$command[0]);
            }
            usleep(50000);
        }
        $closed = proc_close($process);
        if ($exitCode < 0) {
            $exitCode = (int) $closed;
        }
        $stdout = is_file($outFile) ? (string) file_get_contents($outFile) : '';
        $stderr = is_file($errFile) ? (string) file_get_contents($errFile) : '';
        @unlink($outFile);
        @unlink($errFile);

        return ['code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function cleanProcessEnv(): array
    {
        $keys = PHP_OS_FAMILY === 'Windows'
            ? ['SystemRoot', 'SystemDrive', 'windir', 'ComSpec', 'PATH', 'PATHEXT', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'USERNAME']
            : ['PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL'];
        $environment = [];
        foreach ($keys as $key) {
            $value = getenv($key);
            if ($value !== false && $value !== '') {
                $environment[$key] = $value;
            }
        }

        return $environment;
    }

    private function sanitizeLibpqEnvironment(): void
    {
        $names = [
            'PGHOST', 'PGHOSTADDR', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD', 'PGPASSFILE',
            'PGSERVICE', 'PGSERVICEFILE', 'PGSSLMODE', 'PGSSLROOTCERT', 'PGSSLCERT', 'PGSSLKEY',
            'PGOPTIONS', 'PGCONNECT_TIMEOUT', 'PGCLIENTENCODING', 'PGAPPNAME', 'PGTZ', 'PGGEQO',
            'PGSYSCONFDIR', 'PGLOCALEDIR', 'PGCHANNELBINDING', 'PGGSSENCMODE', 'PGKRBSRVNAME', 'PGGSSLIB', 'PGREQUIRESSL',
        ];
        foreach ($names as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    private function cleanup(): array
    {
        $errors = [];
        $run = function (string $label, callable $callback, array &$errors): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $errors[] = $label.': '.$exception->getMessage();
            }
        };

        if ($this->booted) {
            $run('tenancy end', function (): void {
                if (app()->bound('tenancy') && tenancy()->initialized) {
                    tenancy()->end();
                }
            }, $errors);
            $run('purge connections', function (): void {
                DB::purge('tenant');
                if ($this->centralConnection !== null) {
                    DB::purge($this->centralConnection);
                }
            }, $errors);
        }

        $run('stop postgres', function (): void {
            $this->stopDisposablePostgres();
        }, $errors);
        $run('restore config', function (): void {
            if ($this->originalConfig !== null) {
                $snapshot = $this->originalConfig;
                $this->originalConfig = null;
                config($snapshot);
                try {
                    DB::setDefaultConnection((string) config('database.default'));
                } catch (Throwable) {
                }
            }
        }, $errors);
        $run('remove cluster dir', function (): void {
            $this->removeClusterDir();
        }, $errors);
        $this->centralConnection = null;

        return $errors;
    }

    private function stopDisposablePostgres(): void
    {
        if ($this->dataDir === null) {
            return;
        }
        $postmasterPid = $this->dataDir.DIRECTORY_SEPARATOR.'postmaster.pid';
        if (! $this->clusterStarted && ! is_file($postmasterPid)) {
            return;
        }
        try {
            $pgCtl = $this->pgBinary('pg_ctl');
            $this->runProcess([$pgCtl, '-D', $this->dataDir, '-m', 'fast', '-w', '-t', '60', 'stop']);
            $status = $this->runProcess([$pgCtl, '-D', $this->dataDir, 'status']);
            if ($status['code'] === 0) {
                $this->runProcess([$pgCtl, '-D', $this->dataDir, '-m', 'immediate', '-w', '-t', '15', 'stop']);
                $status = $this->runProcess([$pgCtl, '-D', $this->dataDir, 'status']);
            }
            if ($status['code'] === 0) {
                throw new RuntimeException('Disposable PostgreSQL cluster is still running.'.$this->logTail());
            }
        } finally {
            $this->clusterStarted = false;
        }
    }

    private function removeClusterDir(): void
    {
        if ($this->clusterDir === null) {
            return;
        }
        $dir = $this->clusterDir;
        $this->clusterDir = null;
        if (! is_dir($dir)) {
            return;
        }
        $resolved = realpath($dir);
        $temp = realpath(sys_get_temp_dir());
        if ($resolved === false || $temp === false || ! $this->pathIsWithin($resolved, $temp)) {
            throw new RuntimeException('Refusing to remove a cluster directory outside the system temporary directory.');
        }
        $this->assertOutsideRepository($resolved);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($resolved);
    }

    private function assertOutsideRepository(string $path): void
    {
        foreach (array_filter([realpath(base_path()), realpath(base_path('..'))]) as $root) {
            if ($this->pathIsWithin($path, $root)) {
                throw new RuntimeException('Disposable PostgreSQL cluster directory must stay outside the repository.');
            }
        }
    }

    private function pathIsWithin(string $path, string $directory): bool
    {
        $normalizedPath = rtrim(strtolower(str_replace('\\', '/', $path)), '/').'/';
        $normalizedDirectory = rtrim(strtolower(str_replace('\\', '/', $directory)), '/').'/';

        return str_starts_with($normalizedPath, $normalizedDirectory);
    }

    private function samePath(string $first, string $second): bool
    {
        $normalize = fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', realpath($path) ?: $path)), '/');

        return $normalize($first) === $normalize($second);
    }

    private function processOutput(array $result): string
    {
        return trim($result['stdout']."\n".$result['stderr']);
    }

    private function logTail(): string
    {
        if ($this->logFile === null || ! is_file($this->logFile)) {
            return '';
        }
        $content = (string) file_get_contents($this->logFile);

        return $content === '' ? '' : "\n".substr($content, -2000);
    }

    private function envValue(string $name): ?string
    {
        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
