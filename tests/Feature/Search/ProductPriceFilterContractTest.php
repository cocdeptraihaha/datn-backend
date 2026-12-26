<?php

namespace Tests\Feature\Search;

use App\Models\Category;
use App\Models\Product;
use App\Services\Search\KeywordProductSearch;
use App\Services\Search\ProductSearchService;
use App\Services\Search\SearchQueryNormalizer;
use App\Services\Search\SemanticProductSearch;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TenantApiTestCase;

class ProductPriceFilterContractTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false, 'semantic-search.dimensions' => 3]);
        Http::fake();
    }

    public function test_keyword_and_portable_vector_filter_category_descendants_and_price_before_candidate_limit(): void
    {
        $this->actingAsTenantRole('owner');
        $pants = Category::create(['name' => 'Pants', 'slug' => 'pants']);
        $shorts = Category::create(['name' => 'Shorts', 'slug' => 'shorts', 'parent_id' => $pants->id]);
        $shirt = Category::create(['name' => 'Shirts', 'slug' => 'shirts']);

        $below = $this->product('Item cheap', $pants, 200000, [1, 0, 0]);
        $included = $this->product('Item correct', $shorts, 200000.50, [0.8, 0.6, 0]);
        $upper = $this->product('Item upper', $shorts, 300000, [0.6, 0.8, 0]);
        $above = $this->product('Item expensive', $pants, 300000.01, [1, 0, 0]);
        $outside = $this->product('Item other category', $shirt, 250000, [1, 0, 0]);
        $this->product('Item inactive', $pants, 250000, [1, 0, 0], false);

        $filters = ['category_id' => $pants->id, 'min_price' => 200000, 'max_price' => 300000, 'min_exclusive' => true, 'max_exclusive' => false];
        $normalized = app(SearchQueryNormalizer::class)->normalize('Item');
        $keyword = app(KeywordProductSearch::class)->search($normalized, $filters);
        $this->assertEqualsCanonicalizing([$included->id, $upper->id], $keyword['ids']);

        $vector = app(SemanticProductSearch::class)->search([1, 0, 0], $filters, 1);
        $this->assertSame([$included->id], array_column($vector, 'product_id'), 'A high-similarity out-of-budget/cat item must not consume top-K');

        $ranked = app(ProductSearchService::class)->rank('Item', $filters);
        $this->assertEqualsCanonicalizing([$included->id, $upper->id], $ranked['ids']);

        $all = app(ProductSearchService::class)->rank('Item');
        $this->assertEqualsCanonicalizing([$below->id, $included->id, $upper->id, $above->id, $outside->id], $all['ids']);

        $categoryOnly = app(ProductSearchService::class)->rank('Item', ['category_id' => $pants->id, 'min_price' => null, 'max_price' => null]);
        $this->assertEqualsCanonicalizing([$below->id, $included->id, $upper->id, $above->id], $categoryOnly['ids']);

        $upperOnly = app(ProductSearchService::class)->rank('Item', ['max_price' => 200000]);
        $this->assertSame([$below->id], $upperOnly['ids']);
        $lowerOnly = app(ProductSearchService::class)->rank('Item', ['min_price' => 300000, 'min_exclusive' => true]);
        $this->assertSame([$above->id], $lowerOnly['ids']);
        Http::assertNothingSent();
    }

    public function test_postgresql_vector_query_places_bound_predicates_before_order_and_limit_with_bound_parameters(): void
    {
        // Exercise PostgreSQL SQL construction with a fake connection;
        // no network/PG listener access is needed or performed.
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('select')->once()->withArgs(function (string $sql, array $bindings): bool {
            $this->assertStringContainsString('WITH RECURSIVE category_descendants', $sql);
            $this->assertStringContainsString('p.base_price > ? AND p.base_price <= ?', $sql);
            $this->assertLessThan(strpos($sql, 'ORDER BY'), strpos($sql, 'p.base_price > ?'));
            $this->assertStringContainsString('LIMIT 1', $sql);
            $this->assertSame([7, 200000, 300000], array_slice($bindings, 2, 3));

            return true;
        })->andReturn([]);
        DB::shouldReceive('connection')->once()->andReturn($connection);

        $this->assertSame([], app(SemanticProductSearch::class)->search([1, 0, 0], [
            'category_id' => 7, 'min_price' => 200000, 'max_price' => 300000,
            'min_exclusive' => true, 'max_exclusive' => false,
        ], 1));
    }

    private function product(string $name, Category $category, float $price, array $vector, bool $active = true): Product
    {
        $product = Product::create([
            'name' => $name, 'slug' => 'test-'.uniqid(), 'category_id' => $category->id,
            'base_price' => $price, 'is_active' => $active,
        ]);

        DB::table('product_embeddings')->insert([
            'product_id' => $product->id,
            'model_version' => (string) config('semantic-search.model'),
            'content_hash' => hash('sha256', (string) $product->id),
            'embedding' => json_encode($vector),
            'embedded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }
}
