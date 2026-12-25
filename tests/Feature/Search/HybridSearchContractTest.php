<?php

namespace Tests\Feature\Search;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\ProductVariant;
use App\Services\Search\EmbeddingService;
use App\Services\Search\ProductSearchService;
use App\Services\Search\SearchQueryNormalizer;
use Mockery;
use RuntimeException;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class HybridSearchContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    public function test_flag_off_uses_improved_keyword_search_without_calling_ai(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();

        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $this->makeProduct('Bình giữ nhiệt');
        $this->makeProduct('Bình thường');

        $response = $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('binh giu nhiet')))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bình giữ nhiệt');

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'tenant', 'tenant_id']);
        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('meta.tenant', $tenant->id);

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('BÌNH GIỮ NHIỆT')))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bình giữ nhiệt');

        $this->makeProduct('Chảo chống dính đá mây');
        $this->makeProduct('Chảo chống dính');

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('chao chong dinh')))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Chảo chống dính');
    }

    public function test_semantic_fallback_on_ai_failure_is_returned_but_never_cached(): void
    {
        $this->enableSemantic();
        [, , $domain] = $this->actingAsTenantRole('owner');

        $keyword = $this->makeProduct('Dụng cụ mang nước');
        $semantic = $this->makeProduct('Bình giữ nhiệt');
        $this->embed($semantic, [1.0, 0.0, 0.0]);
        $this->embed($keyword, [0.0, 1.0, 0.0]);

        $calls = 0;
        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldReceive('embedQuery')->andReturnUsing(function () use (&$calls) {
            $calls++;

            if ($calls === 1) {
                throw new RuntimeException('timeout');
            }

            if ($calls === 2) {
                return null;
            }

            return [1.0, 0.0, 0.0];
        });
        $this->app->instance(EmbeddingService::class, $mock);

        $url = $this->tenantUrl($domain, 'products?search='.urlencode('dung cu mang nuoc'));

        foreach ([1, 2] as $fallbackAttempt) {
            $this->getJson($url)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.name', 'Dụng cụ mang nước');
        }

        $third = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(3, $calls);
        $this->assertEqualsCanonicalizing(['Bình giữ nhiệt', 'Dụng cụ mang nước'], collect($third->json('data'))->pluck('name')->all());
    }

    public function test_exact_sku_match_ranks_first_and_skips_ai(): void
    {
        $this->enableSemantic();
        [, , $domain] = $this->actingAsTenantRole('owner');

        $withSku = $this->makeProduct('Sản phẩm phụ một');
        $this->makeVariant($withSku, 'AO-1');
        $this->makeProduct('Áo thun AO-1 đặc biệt');
        $this->bindNoEmbedding();

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('AO-1')))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Sản phẩm phụ một');
    }

    public function test_inactive_products_are_excluded_from_keyword_and_semantic_results(): void
    {
        $this->enableSemantic();
        [, , $domain] = $this->actingAsTenantRole('owner');

        $active = $this->makeProduct('Chảo chống dính');
        $inactive = $this->makeProduct('Chảo chống dính ẩn', 100000, false);
        $this->embed($active, [1.0, 0.0, 0.0]);
        $this->embed($inactive, [1.0, 0.0, 0.0]);

        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldReceive('embedQuery')->once()->andReturn([1.0, 0.0, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('chao chong dinh')))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Chảo chống dính');
    }

    public function test_parent_category_filter_includes_descendants_before_semantic_candidates(): void
    {
        $this->enableSemantic();
        config(['semantic-search.candidates' => 1]);
        [, , $domain] = $this->actingAsTenantRole('owner');

        $kitchen = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $living = Category::create(['name' => 'Phòng khách', 'slug' => 'phong-khach']);
        $child = Category::create(['name' => 'Bình', 'slug' => 'binh', 'parent_id' => $kitchen->id]);
        $grandchild = Category::create(['name' => 'Bình giữ nhiệt', 'slug' => 'binh-giu-nhiet', 'parent_id' => $child->id]);

        $nearer = $this->makeProduct('Sản phẩm gần', 100000, true, $living->id);
        $this->embed($nearer, [1.0, 0.0, 0.0]);
        $eligible = $this->makeProduct('Bình giữ nhiệt', 100000, true, $grandchild->id);
        $this->embed($eligible, [0.0, 1.0, 0.0]);

        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldReceive('embedQuery')->once()->andReturn([1.0, 0.0, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);

        $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode('dung cu mang nuoc').'&category_id='.$kitchen->id))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bình giữ nhiệt');
    }

    public function test_keyword_search_is_not_capped_and_paginates_deterministically(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();

        [, , $domain] = $this->actingAsTenantRole('owner');

        for ($i = 1; $i <= 55; $i++) {
            $this->makeProduct('Áo khoác '.$i, 1000 + ($i % 7));
        }

        $url = fn (int $page, string $sort = 'relevance'): string => $this->tenantUrl(
            $domain,
            'products?search='.urlencode('ao khoac').'&per_page=20&page='.$page.'&sort='.$sort,
        );

        $page1 = $this->getJson($url(1))->assertOk();
        $this->assertEnvelope($page1, ['current_page', 'last_page', 'per_page', 'total']);
        $page1->assertJsonPath('meta.total', 55)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonCount(20, 'data');

        $page2 = $this->getJson($url(2))->assertOk()->assertJsonCount(20, 'data');
        $page3 = $this->getJson($url(3))->assertOk()->assertJsonCount(15, 'data');

        $ids = array_merge($page1->json('data.*.id'), $page2->json('data.*.id'), $page3->json('data.*.id'));
        $this->assertCount(55, array_unique($ids));

        $again = $this->getJson($url(1))->assertOk();
        $this->assertSame($page1->json('data.*.id'), $again->json('data.*.id'));

        $priceSorted = $this->getJson($url(1, 'price_asc'))->assertOk();
        $prices = array_map('floatval', $priceSorted->json('data.*.base_price'));
        $sorted = $prices;
        sort($sorted);
        $this->assertSame($sorted, $prices);
    }

    public function test_search_cache_is_invalidated_after_product_update(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();

        [, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct('Áo gió');
        $url = $this->tenantUrl($domain, 'products?search='.urlencode('ao'));

        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Áo gió');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');

        $this->putJson($this->adminUrl('admin/products/'.$product->id), ['name' => 'Quần jeans'])->assertOk();

        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_search_rejects_malformed_parameter_types(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();
        [, , $domain] = $this->actingAsTenantRole('owner');

        $cases = [
            ['search' => ['ao']],
            ['search' => 'ao', 'category_id' => ['1']],
            ['search' => 'ao', 'category_slug' => ['ao']],
            ['search' => 'ao', 'sort' => ['relevance']],
            ['search' => 'ao', 'page' => ['1']],
            ['search' => 'ao', 'per_page' => ['10']],
            ['search' => 'ao', 'page' => 'abc'],
            ['search' => 'ao', 'per_page' => 'abc'],
        ];

        foreach ($cases as $query) {
            $this->getJson($this->tenantUrl($domain, 'products?'.http_build_query($query)))
                ->assertStatus(422);
        }
    }

    public function test_search_enforces_query_length_and_pagination_bounds(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();
        [, , $domain] = $this->actingAsTenantRole('owner');
        $url = fn (array $params): string => $this->tenantUrl($domain, 'products?'.http_build_query($params));

        $this->getJson($url(['search' => 'ao', 'per_page' => ProductSearchService::MAX_PER_PAGE + 1]))->assertStatus(422);
        $this->getJson($url(['search' => 'ao', 'per_page' => 0]))->assertStatus(422);
        $this->getJson($url(['search' => 'ao', 'page' => ProductSearchService::MAX_PAGE + 1]))->assertStatus(422);
        $this->getJson($url(['search' => 'ao', 'page' => 0]))->assertStatus(422);
        $this->getJson($url(['search' => str_repeat('ả', SearchQueryNormalizer::MAX_QUERY_LENGTH + 1)]))->assertStatus(422);

        $this->getJson($url(['search' => 'ao', 'per_page' => 50]))->assertOk();
        $this->getJson($url(['search' => 'ao', 'per_page' => ProductSearchService::MAX_PER_PAGE]))->assertOk();
        $this->getJson($url(['search' => str_repeat('ả', SearchQueryNormalizer::MAX_QUERY_LENGTH)]))->assertOk();
    }

    public function test_exhausted_search_rate_limit_keeps_browsing_and_other_tenant_available(): void
    {
        config(['semantic-search.enabled' => false]);
        $this->bindNoEmbedding();
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->makeProduct('Áo gió');
        $searchUrl = $this->tenantUrl($domain, 'products?search='.urlencode('ao'));

        $this->getJson($searchUrl)->assertOk()->assertHeader('X-RateLimit-Limit', '60');

        for ($i = 1; $i < 60; $i++) {
            $this->getJson($searchUrl)->assertOk();
        }

        $limited = $this->getJson($searchUrl)->assertStatus(429);
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));

        $this->getJson($this->tenantUrl($domain, 'products'))
            ->assertOk()
            ->assertHeaderMissing('X-RateLimit-Limit')
            ->assertHeaderMissing('Retry-After');

        $this->getJson($this->tenantUrl($domain, 'products?search='))
            ->assertOk()
            ->assertHeaderMissing('X-RateLimit-Limit');

        [, , $otherDomain] = $this->actingAsTenantRole('owner');
        $this->getJson($this->tenantUrl($otherDomain, 'products?search='.urlencode('ao')))
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '60');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50']);
        $this->getJson($searchUrl)->assertOk()->assertHeader('X-RateLimit-Limit', '60');
    }

    private function bindNoEmbedding(): void
    {
        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldNotReceive('embedQuery');
        $this->app->instance(EmbeddingService::class, $mock);
    }

    private function enableSemantic(): void
    {
        config(['semantic-search.enabled' => true, 'semantic-search.dimensions' => 3, 'semantic-search.min_length' => 3, 'semantic-search.candidates' => 50, 'semantic-search.cache_ttl' => 300, 'semantic-search.model' => 'embeddinggemma-300m-q4']);
    }

    private function makeProduct(string $name, float $price = 100000, bool $active = true, ?int $categoryId = null): Product
    {
        return Product::create(['name' => $name, 'slug' => 'sp-'.uniqid(), 'base_price' => $price, 'is_active' => $active, 'category_id' => $categoryId]);
    }

    private function makeVariant(Product $product, string $sku): ProductVariant
    {
        return ProductVariant::create(['product_id' => $product->id, 'sku' => $sku, 'price' => $product->base_price, 'stock_quantity' => 1, 'is_active' => true]);
    }

    private function embed(Product $product, array $vector): void
    {
        ProductEmbedding::create(['product_id' => $product->id, 'embedding' => json_encode($vector), 'content_hash' => hash('sha256', (string) $product->id), 'model_version' => 'embeddinggemma-300m-q4', 'embedded_at' => now()]);
    }
}
