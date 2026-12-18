<?php

namespace Tests\Feature\Search;

use App\Models\Category;
use App\Models\Product;
use App\Services\Search\SemanticProductSearch;
use Illuminate\Support\Facades\DB;
use Tests\TenantApiTestCase;

class SemanticProductSearchTest extends TenantApiTestCase
{
    private SemanticProductSearch $search;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'semantic-search' => [
                'enabled' => true,
                'indexing_enabled' => true,
                'url' => 'http://127.0.0.1:8100',
                'model' => 'embeddinggemma-300m-q4',
                'dimensions' => 3,
                'connect_timeout' => 0.1,
                'query_timeout' => 0.5,
                'product_timeout' => 1.0,
                'query_cache_ttl' => 3600,
                'cache_ttl' => 300,
                'candidates' => 50,
                'min_length' => 3,
            ],
        ]);

        $this->search = app(SemanticProductSearch::class);
    }

    public function test_search_filters_embeddings_by_configured_model_version(): void
    {
        $current = $this->makeProduct('Current model product');
        $obsolete = $this->makeProduct('Obsolete model product');
        $this->embed($current, [0.6, 0.8, 0.0], 'embeddinggemma-300m-q4');
        $this->embed($obsolete, [1.0, 0.0, 0.0], 'old-model-v1');

        $rows = $this->search->search([1.0, 0.0, 0.0]);

        $this->assertSame([$current->id], array_column($rows, 'product_id'));

        config(['semantic-search.model' => 'old-model-v1']);

        $rows = $this->search->search([1.0, 0.0, 0.0]);

        $this->assertSame([$obsolete->id], array_column($rows, 'product_id'));
        $this->assertSame(1.0, $rows[0]['similarity']);
    }

    public function test_search_applies_model_active_category_and_limit_filters_in_portable_sql(): void
    {
        $kitchen = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $living = Category::create(['name' => 'Phòng khách', 'slug' => 'phong-khach']);

        $near = $this->makeProduct('Kitchen near', true, $kitchen->id);
        $farther = $this->makeProduct('Kitchen farther', true, $kitchen->id);
        $obsolete = $this->makeProduct('Kitchen obsolete', true, $kitchen->id);
        $inactive = $this->makeProduct('Kitchen inactive', false, $kitchen->id);
        $otherCategory = $this->makeProduct('Living closer', true, $living->id);

        $this->embed($near, [0.9, 0.4359, 0.0]);
        $this->embed($farther, [0.6, 0.8, 0.0]);
        $this->embed($obsolete, [1.0, 0.0, 0.0], 'old-model-v1');
        $this->embed($inactive, [1.0, 0.0, 0.0]);
        $this->embed($otherCategory, [1.0, 0.0, 0.0]);

        $rows = $this->search->search([1.0, 0.0, 0.0], ['category_id' => $kitchen->id], 2);

        $this->assertSame([$near->id, $farther->id], array_column($rows, 'product_id'));

        $limited = $this->search->search([1.0, 0.0, 0.0], ['category_id' => $kitchen->id], 1);

        $this->assertSame([$near->id], array_column($limited, 'product_id'));
    }

    public function test_search_rejects_invalid_query_vectors(): void
    {
        $product = $this->makeProduct('Valid product');
        $this->embed($product, [1.0, 0.0, 0.0]);

        $invalidVectors = [
            [],
            [1.0, 0.0],
            [1.0, 0.0, 0.0, 0.0],
            [1.0, 0.0, 'NaN'],
            [INF, 0.0, 0.0],
            [0.0, 0.0, 0.0],
            ['x' => 1.0, 'y' => 0.0, 'z' => 0.0],
        ];

        foreach ($invalidVectors as $vector) {
            $this->assertSame([], $this->search->search($vector));
        }

        $this->assertSame([$product->id], array_column($this->search->search([1.0, 0.0, 0.0]), 'product_id'));
    }

    public function test_portable_search_skips_corrupt_or_invalid_stored_vectors(): void
    {
        $valid = $this->makeProduct('Valid embedding');
        $wrongDimensions = $this->makeProduct('Wrong dimensions');
        $corruptJson = $this->makeProduct('Corrupt json');
        $nonNumeric = $this->makeProduct('Non numeric');
        $zeroVector = $this->makeProduct('Zero vector');
        $objectShape = $this->makeProduct('Object shape');

        $this->embed($valid, [1.0, 0.0, 0.0]);
        $this->embed($wrongDimensions, [], 'embeddinggemma-300m-q4', '[1,0]');
        $this->embed($corruptJson, [], 'embeddinggemma-300m-q4', 'not-json');
        $this->embed($nonNumeric, [], 'embeddinggemma-300m-q4', '["NaN",0,0]');
        $this->embed($zeroVector, [], 'embeddinggemma-300m-q4', '[0,0,0]');
        $this->embed($objectShape, [], 'embeddinggemma-300m-q4', '{"a":1,"b":0,"c":0}');

        $rows = $this->search->search([1.0, 0.0, 0.0]);

        $this->assertSame([$valid->id], array_column($rows, 'product_id'));
    }

    private function makeProduct(string $name, bool $active = true, ?int $categoryId = null): Product
    {
        return Product::create([
            'name' => $name,
            'slug' => 'sp-'.uniqid(),
            'category_id' => $categoryId,
            'base_price' => 100000,
            'is_active' => $active,
        ]);
    }

    private function embed(Product $product, array $vector, ?string $modelVersion = null, ?string $rawEmbedding = null): void
    {
        $now = now();

        DB::table('product_embeddings')->insert([
            'product_id' => $product->id,
            'embedding' => $rawEmbedding ?? json_encode($vector),
            'content_hash' => hash('sha256', (string) $product->id),
            'model_version' => $modelVersion ?? (string) config('semantic-search.model'),
            'embedded_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
