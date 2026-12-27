<?php

namespace Tests\Feature\Search;

use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Services\Search\EmbeddingService;
use App\Services\Search\VietnameseSemanticFilter;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TenantApiTestCase;

class VietnameseSemanticFilterTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'semantic-search.enabled' => true,
            'semantic-search.indexing_enabled' => false,
            'semantic-search.dimensions' => 3,
            'semantic-search.vi_filter_enabled' => true,
            'semantic-search.vi_min_similarity' => 0.61,
        ]);
        Http::fake();
    }

    public function test_classifier_is_conservative_about_mixed_or_ambiguous_queries(): void
    {
        $filter = app(VietnameseSemanticFilter::class);

        foreach (['quần dài', 'Ao khoac', 'quần yếm', 'quần yếm màu xanh', "a\u{0301}o khoac", 'điện thoại', 'bình giữ nhiệt', 'binh giu nhiet'] as $query) {
            $this->assertTrue($filter->appliesTo($query), $query);
        }

        foreach (['ao', 'men', 'sale', 'summer linen shirt', 'áo jacket', 'áo thun cotton', 'quần jean', 'áo sơ mi UNIQLO', 'AO-1', 'café', 'té rouge', '夏 áo', ''] as $query) {
            $this->assertFalse($filter->appliesTo($query), $query);
        }
    }

    public function test_filter_includes_exact_boundary_and_does_not_touch_other_languages(): void
    {
        $filter = app(VietnameseSemanticFilter::class);
        $rows = [
            ['product_id' => 1, 'similarity' => 0.8],
            ['product_id' => 2, 'similarity' => 0.61],
            ['product_id' => 3, 'similarity' => 0.6099999],
            ['product_id' => 4, 'similarity' => NAN],
        ];

        $this->assertSame([1, 2], array_column($filter->filter('quần dài', $rows), 'product_id'));
        $this->assertSame([1, 2, 3, 4], array_column($filter->filter('long trousers', $rows), 'product_id'));
        $this->assertSame([1, 2, 3, 4], array_column($filter->filter('quần dài trousers', $rows), 'product_id'));
        config(['semantic-search.model' => 'unvalidated-model']);
        $this->assertSame([1, 2, 3, 4], array_column($filter->filter('quần dài', $rows), 'product_id'));
        config(['semantic-search.model' => 'embeddinggemma-300m-q4', 'semantic-search.vi_min_similarity' => -9]);
        $this->assertSame([1, 2], array_column($filter->filter('quần dài', $rows), 'product_id'));
        config(['semantic-search.vi_filter_enabled' => false]);
        $this->assertSame([1, 2, 3, 4], array_column($filter->filter('quần dài', $rows), 'product_id'));
        Http::assertNothingSent();
    }

    public function test_semantic_floor_preserves_keyword_and_excludes_only_semantic_candidates(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $keyword = $this->product('Quần dài dáng rộng', [0, 1, 0]);
        $similar = $this->product('Mẫu số 1', [0.8, 0.6, 0]);
        $this->product('Mẫu số 2', [0.6, 0.8, 0]);
        $this->mockQuery();

        foreach (['quần dài', 'quan dai'] as $query) {
            $result = $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode($query)))
                ->assertOk()
                ->assertJsonPath('meta.total', 2);

            $this->assertSame([$keyword->id, $similar->id], $result->json('data.*.id'));
        }

        foreach (['long trousers', 'quần dài trousers', 'quan'] as $query) {
            $this->getJson($this->tenantUrl($domain, 'products?search='.urlencode($query)))
                ->assertOk()->assertJsonPath('meta.total', 3);
        }

        Http::assertNothingSent();
    }

    public function test_no_match_can_be_empty_and_cache_never_crosses_filter_config(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->product('Mẫu số 1', [0.6, 0.8, 0]);
        $this->mockQuery();
        $url = $this->tenantUrl($domain, 'products?search='.urlencode('bình giữ nhiệt'));

        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        config(['semantic-search.vi_min_similarity' => 0.54]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1);
        config(['semantic-search.vi_min_similarity' => 0.61]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        config(['semantic-search.vi_filter_enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1);
        Http::assertNothingSent();
    }

    private function product(string $name, array $vector): Product
    {
        $product = Product::create(['name' => $name, 'slug' => 'sp-'.uniqid(), 'base_price' => 100000, 'is_active' => true]);
        ProductEmbedding::create([
            'product_id' => $product->id, 'embedding' => json_encode($vector), 'model_version' => 'embeddinggemma-300m-q4',
            'content_hash' => hash('sha256', (string) $product->id), 'embedded_at' => now(),
        ]);

        return $product;
    }

    private function mockQuery(): void
    {
        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldReceive('embedQuery')->andReturn([1.0, 0.0, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);
    }
}
