<?php

namespace Tests\Feature\Search;

use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Services\Catalog\RelatedProductService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RelatedProductsTenantIsolationTest extends TestCase
{
    /** @var array<int, string> */
    private array $connections = [];

    private ?string $originalDefault = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array', 'semantic-search.enabled' => true, 'semantic-search.indexing_enabled' => false,
            'semantic-search.model' => 'embeddinggemma-300m-q4', 'semantic-search.dimensions' => 3,
            'semantic-search.candidates' => 50,
        ]);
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

    public function test_related_products_only_read_products_and_embeddings_from_the_current_tenant_connection(): void
    {
        $connectionA = $this->makeTenantConnection();
        $connectionB = $this->makeTenantConnection();
        $this->seedTenant($connectionA, 910001);
        $this->seedTenant($connectionB, 920001);

        DB::setDefaultConnection($connectionA);
        $sourceA = Product::query()->findOrFail(910001);
        $cardsA = app(RelatedProductService::class)->related($sourceA, 5);
        $this->assertSame([910002, 910003], array_column($cardsA, 'id'));

        DB::setDefaultConnection($connectionB);
        $sourceB = Product::query()->findOrFail(920001);
        $cardsB = app(RelatedProductService::class)->related($sourceB, 5);
        $this->assertSame([920002, 920003], array_column($cardsB, 'id'));
    }

    private function makeTenantConnection(): string
    {
        $name = 'related_tenant_'.bin2hex(random_bytes(4));
        config(["database.connections.$name" => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge($name);
        $this->connections[] = $name;
        $this->artisan('migrate', [
            '--database' => $name, '--path' => base_path('database/migrations/tenant'), '--realpath' => true, '--force' => true,
        ])->assertSuccessful();

        return $name;
    }

    private function seedTenant(string $connection, int $baseId): void
    {
        DB::setDefaultConnection($connection);
        $this->createProduct($baseId, 'Source product', [1.0, 0.0, 0.0]);
        $this->createProduct($baseId + 1, 'Semantic neighbour', [1.0, 0.0, 0.0]);
        $this->createProduct($baseId + 2, 'Lower similarity', [0.6, 0.8, 0.0]);
    }

    private function createProduct(int $id, string $name, array $vector): void
    {
        $product = new Product(['name' => $name, 'slug' => 'sp-'.$id, 'base_price' => 100000, 'is_active' => true]);
        $product->id = $id;
        $product->save();
        ProductEmbedding::create([
            'product_id' => $id, 'embedding' => json_encode($vector),
            'content_hash' => hash('sha256', $name.'-'.$id),
            'model_version' => 'embeddinggemma-300m-q4', 'embedded_at' => now(),
        ]);
    }
}
