<?php

namespace Tests\Feature\Search;

use App\Models\Product;
use App\Models\Tenant;
use App\Services\Search\EmbeddingService;
use App\Services\Search\ProductSearchService;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class SearchTenantIsolationTest extends TestCase
{
    /** @var array<int, string> */
    private array $connections = [];

    private ?string $originalDefault = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'semantic-search.enabled' => true, 'semantic-search.dimensions' => 3, 'semantic-search.min_length' => 3, 'semantic-search.candidates' => 50, 'semantic-search.cache_ttl' => 0]);
        $this->originalDefault = DB::getDefaultConnection();
    }

    protected function tearDown(): void
    {
        if ($this->originalDefault !== null) {
            DB::setDefaultConnection($this->originalDefault);
        }

        foreach ($this->connections as $connection) {
            DB::purge($connection);
        }

        parent::tearDown();
    }

    public function test_keyword_and_semantic_search_only_read_current_tenant_connection(): void
    {
        $connectionA = $this->makeTenantConnection();
        $connectionB = $this->makeTenantConnection();
        $this->seedTenant($connectionA, 900001, 'Sản phẩm A');
        $this->seedTenant($connectionB, 900002, 'Sản phẩm B');

        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldReceive('embedQuery')->andReturn([1.0, 0.0, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);
        $service = app(ProductSearchService::class);

        DB::setDefaultConnection($connectionA);
        $this->assertSame([900001], $service->search('dung cu', [], 'relevance', 1, 12, true)['ids']);
        $this->assertSame([900001], $service->search('san pham', [], 'relevance', 1, 12, false)['ids']);

        DB::setDefaultConnection($connectionB);
        $this->assertSame([900002], $service->search('dung cu', [], 'relevance', 1, 12, true)['ids']);
        $this->assertSame([900002], $service->search('san pham', [], 'relevance', 1, 12, false)['ids']);

        $bounded = $service->search('san pham', [], 'relevance', PHP_INT_MAX, 1000000, false);
        $this->assertSame([], $bounded['ids']);
        $this->assertSame(ProductSearchService::MAX_PER_PAGE, $bounded['per_page']);
    }

    public function test_search_cache_key_is_scoped_by_tenant(): void
    {
        config(['tenancy.bootstrappers' => []]);
        tenancy()->initialize(new Tenant(['id' => 'tenant-a']));
        $keyA = StorefrontCache::searchKey('fingerprint', 'embeddinggemma-300m-q4');
        tenancy()->end();

        tenancy()->initialize(new Tenant(['id' => 'tenant-b']));
        $keyB = StorefrontCache::searchKey('fingerprint', 'embeddinggemma-300m-q4');
        tenancy()->end();

        $this->assertStringContainsString(':tenant-a:', $keyA);
        $this->assertStringContainsString(':tenant-b:', $keyB);
        $this->assertNotSame($keyA, $keyB);
    }

    private function makeTenantConnection(): string
    {
        $name = 'search_tenant_'.bin2hex(random_bytes(4));
        config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge($name);
        $this->connections[] = $name;

        $this->artisan('migrate', [
            '--database' => $name,
            '--path' => base_path('database/migrations/tenant'),
            '--realpath' => true,
            '--force' => true,
        ])->assertSuccessful();

        return $name;
    }

    private function seedTenant(string $connection, int $productId, string $name): void
    {
        DB::setDefaultConnection($connection);
        $product = new Product(['name' => $name, 'slug' => 'sp-'.$productId, 'base_price' => 100000, 'is_active' => true]);
        $product->id = $productId;
        $product->save();
        $now = now();
        DB::connection($connection)->table('product_embeddings')->insert([
            'product_id' => $productId,
            'embedding' => json_encode([1.0, 0.0, 0.0]),
            'content_hash' => hash('sha256', $name),
            'model_version' => 'embeddinggemma-300m-q4',
            'embedded_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
