<?php

namespace Tests\Feature\Search;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SitePage;
use App\Models\UserTenant;
use App\Services\Catalog\RelatedProductService;
use App\Services\Search\EmbeddingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TenantApiTestCase;

class RelatedProductsTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false,
            'semantic-search.model' => 'embeddinggemma-300m-q4', 'semantic-search.dimensions' => 3,
            'semantic-search.candidates' => 50,
        ]);
    }

    public function test_related_price_filter_runs_before_semantic_and_fallback_candidate_limits(): void
    {
        $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $source = $this->product('Nguồn', $category->id);
        $this->embed($source, [1.0, 0.0, 0.0]);
        $affordable = $this->product('Đúng khoảng giá', $category->id, true, '2026-01-01 10:00:00');
        $affordable->update(['base_price' => 850000]);
        ProductVariant::create(['product_id' => $affordable->id, 'sku' => 'RELATED-ACTIVE', 'price' => 350000, 'stock_quantity' => 0, 'is_active' => true]);
        $this->embed($affordable, [0.6, 0.8, 0.0]);
        $fallback = $this->product('Giá tốt chưa có vector', $category->id, true, '2026-01-02 10:00:00');
        $fallback->update(['base_price' => 300000]);
        for ($i = 0; $i < 25; $i++) {
            $expensive = $this->product('Ngoài khoảng giá '.$i, $category->id);
            $expensive->update(['base_price' => 700000]);
            $this->embed($expensive, [1.0, 0.0, 0.0]);
        }
        $this->enableSemantic();
        $this->bindNoEmbedding();
        $rows = app(RelatedProductService::class)->related($source, 2, ['max_price' => 500000, 'max_exclusive' => true, 'display_price' => true]);
        $this->assertSame([$affordable->id, $fallback->id], array_column($rows, 'id'));
    }

    public function test_public_semantic_related_ranks_cross_category_and_matches_storefront_cards(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $kitchen = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $living = Category::create(['name' => 'Phòng khách', 'slug' => 'phong-khach']);
        $source = $this->product('Nồi nấu', $kitchen->id);
        $this->embed($source, [1.0, 0.0, 0.0]);
        $cross = $this->product('Chảo từ', $living->id);
        $this->embed($cross, [1.0, 0.0, 0.0]);
        $media = Media::create([
            'disk' => 'public', 'path' => 'tenants/test/chao.jpg', 'url' => 'https://cdn.test/chao.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 100, 'alt_text' => 'Chảo từ',
        ]);
        ProductImage::create(['product_id' => $cross->id, 'media_id' => $media->id, 'is_thumbnail' => true, 'sort_order' => 0]);
        ProductVariant::create(['product_id' => $cross->id, 'sku' => 'CROSS-ACTIVE', 'price' => 100000, 'stock_quantity' => 4, 'is_active' => true]);
        ProductVariant::create(['product_id' => $cross->id, 'sku' => 'CROSS-INACTIVE', 'price' => 100000, 'stock_quantity' => 5, 'is_active' => false]);
        $same = $this->product('Nồi cùng loại', $kitchen->id);
        $this->embed($same, [0.6, 0.8, 0.0]);
        $this->embed($this->product('Chảo ẩn', $living->id, false), [1.0, 0.0, 0.0]);
        $this->embed($this->product('Chảo model cũ', $kitchen->id), [1.0, 0.0, 0.0], 'old-model-v1');
        $this->product('Chảo thiếu vector', $living->id);

        $this->enableSemantic();
        $this->bindNoEmbedding();
        Queue::fake();

        $byId = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=2'))->assertOk();
        $this->assertSame([$cross->id, $same->id], $byId->json('data.*.id'));
        $byId->assertJsonPath('meta.tenant', $tenant->id);
        $bySlug = $this->getJson($this->tenantUrl($domain, 'products/'.$source->slug.'/related?limit=2'))->assertOk();
        $this->assertSame([$cross->id, $same->id], $bySlug->json('data.*.id'));
        Queue::assertNotPushed(GenerateProductEmbedding::class);

        $listCard = collect($this->getJson($this->tenantUrl($domain, 'products'))->assertOk()->json('data'))
            ->firstWhere('id', $cross->id);
        $relatedCard = $byId->json('data.0');
        $this->assertSame(array_keys($listCard), array_keys($relatedCard));
        $this->assertSame($media->url, $relatedCard['thumbnail']['media']['url']);
        $this->assertCount(1, $relatedCard['variants']);
        $this->assertSame('CROSS-ACTIVE', $relatedCard['variants'][0]['sku']);
        $this->assertArrayHasKey('available', $relatedCard['variants'][0]);
        $this->assertSame($media->url, $relatedCard['images'][0]['media']['url']);
    }

    public function test_semantic_results_are_filled_by_same_category_then_latest_with_stable_tiebreak(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $kitchen = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $living = Category::create(['name' => 'Phòng khách', 'slug' => 'phong-khach']);
        $source = $this->product('Nồi nấu', $kitchen->id, true, '2026-01-01 10:00:00');
        $this->embed($source, [1.0, 0.0, 0.0]);
        $semanticCross = $this->product('Chảo từ', $living->id);
        $this->embed($semanticCross, [0.6, 0.8, 0.0]);
        $sameNewest = $this->product('Nồi mới nhất', $kitchen->id, true, '2026-12-10 10:00:00');
        $sameTieA = $this->product('Nồi cũ A', $kitchen->id, true, '2026-12-05 10:00:00');
        $sameTieB = $this->product('Nồi cũ B', $kitchen->id, true, '2026-12-05 10:00:00');
        $otherNewer = $this->product('Ghế mới', $living->id, true, '2026-12-12 10:00:00');
        $this->product('Ghế cũ', $living->id, true, '2026-12-11 10:00:00');
        $hidden = $this->product('Nồi ẩn', $kitchen->id, false, '2026-12-20 10:00:00');

        $this->enableSemantic();
        $this->bindNoEmbedding();
        $response = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=5'))->assertOk();

        $this->assertSame(
            [$semanticCross->id, $sameNewest->id, $sameTieB->id, $sameTieA->id, $otherNewer->id],
            $response->json('data.*.id'),
        );
        $this->assertNotContains($hidden->id, $response->json('data.*.id'));
    }

    public function test_related_falls_back_when_semantic_is_disabled_or_source_embedding_is_unusable(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $kitchen = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $living = Category::create(['name' => 'Phòng khách', 'slug' => 'phong-khach']);
        $sameCategory = $this->product('Nồi cùng loại', $kitchen->id, true, '2026-12-01 10:00:00');
        $otherCategory = $this->product('Ghế khác loại', $living->id, true, '2026-12-02 10:00:00');
        $semanticCross = $this->product('Chảo semantic', $living->id, true, '2026-11-01 10:00:00');
        $this->embed($semanticCross, [1.0, 0.0, 0.0]);
        $source = $this->product('Nồi nguồn', $kitchen->id, true, '2026-01-01 10:00:00');
        $this->embed($source, [1.0, 0.0, 0.0]);

        $this->bindNoEmbedding();
        Queue::fake();
        $disabled = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=2'))->assertOk();
        $this->assertSame([$sameCategory->id, $otherCategory->id], $disabled->json('data.*.id'));

        $this->enableSemantic();
        $cases = [
            'missing' => null,
            'corrupt' => ['raw' => 'not-json', 'model' => null],
            'old_model' => ['vector' => [1.0, 0.0, 0.0], 'model' => 'old-model-v1'],
            'wrong_dimensions' => ['vector' => [1.0, 0.0], 'model' => null],
        ];

        foreach ($cases as $case) {
            DB::table('product_embeddings')->where('product_id', $source->id)->delete();
            if (is_array($case)) {
                $this->embed($source, $case['vector'] ?? [], $case['model'] ?? null, $case['raw'] ?? null);
            }
            $fallback = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=2'))->assertOk();
            $this->assertSame([$sameCategory->id, $otherCategory->id], $fallback->json('data.*.id'));
        }
        Queue::assertNotPushed(GenerateProductEmbedding::class);
    }

    public function test_limit_defaults_to_eight_caps_at_twenty_four_and_hides_inactive_or_missing_sources(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $source = $this->product('Nồi nấu', $category->id, true, '2026-01-01 10:00:00');
        $ids = [];

        for ($i = 1; $i <= 26; $i++) {
            $ids[] = $this->product('Sản phẩm '.$i, $category->id, true, sprintf('2026-02-%02d 10:00:00', $i))->id;
        }

        $default = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related'))->assertOk();
        $this->assertCount(8, $default->json('data'));
        $default->assertJsonMissingPath('meta.current_page');
        $limited = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=2'))->assertOk();
        $this->assertSame([$ids[25], $ids[24]], $limited->json('data.*.id'));
        $capped = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=30'))->assertOk();
        $this->assertCount(24, $capped->json('data'));
        $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=abc'))->assertStatus(422);
        $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=0'))->assertStatus(422);

        $inactive = $this->product('Nồi ẩn', null, false);
        $this->getJson($this->tenantUrl($domain, 'products/'.$inactive->id.'/related'))->assertNotFound();
        $this->getJson($this->tenantUrl($domain, 'products/'.$inactive->slug.'/related'))->assertNotFound();
        $this->getJson($this->tenantUrl($domain, 'products/999999/related'))->assertNotFound();
    }

    public function test_admin_related_requires_products_view_and_previews_inactive_source(): void
    {
        [$tenant, $user, $domain] = $this->actingAsTenantRole('staff');
        $category = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $source = $this->product('Nồi ẩn', $category->id, false);
        $recommended = $this->product('Nồi gợi ý', $category->id);
        ProductVariant::create(['product_id' => $recommended->id, 'sku' => 'ADMIN-ACTIVE', 'price' => 100000, 'stock_quantity' => 3, 'is_active' => true]);
        ProductVariant::create(['product_id' => $recommended->id, 'sku' => 'ADMIN-INACTIVE', 'price' => 100000, 'stock_quantity' => 4, 'is_active' => false]);
        $listCard = collect($this->getJson($this->tenantUrl($domain, 'products'))->assertOk()->json('data'))
            ->firstWhere('id', $recommended->id);

        $admin = $this->getJson($this->adminUrl('admin/products/'.$source->id.'/related?limit=3'))->assertOk();
        $this->assertSame([$recommended->id], $admin->json('data.*.id'));
        $admin->assertJsonPath('meta.tenant', $tenant->id);
        $this->assertSame(array_keys($listCard), array_keys($admin->json('data.0')));
        $this->assertSame('ADMIN-ACTIVE', $admin->json('data.0.variants.0.sku'));
        $this->assertCount(1, $admin->json('data.0.variants'));
        $this->assertSame(3, $admin->json('data.0.variants.0.available'));
        $this->getJson($this->adminUrl('admin/products/999999/related'))->assertNotFound();

        $membership = UserTenant::query()->where('user_id', $user->id)->where('tenant_id', $tenant->id)->firstOrFail();
        $membership->update(['permissions' => []]);
        $this->getJson($this->adminUrl('admin/products/'.$source->id.'/related'))->assertForbidden();
    }

    public function test_related_cards_batch_variant_availability_in_one_inventory_query(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $source = $this->product('Nồi nấu', $category->id, true, '2026-01-01 10:00:00');
        $expected = [];

        foreach ([4, 7, 9] as $index => $stock) {
            $product = $this->product('Sản phẩm '.($index + 1), $category->id, true, sprintf('2026-02-0%d 10:00:00', $index + 1));
            ProductVariant::create([
                'product_id' => $product->id, 'sku' => 'BATCH-'.$index, 'price' => 100000,
                'stock_quantity' => $stock, 'is_active' => true,
            ]);
            $expected[$product->id] = $stock;
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($this->tenantUrl($domain, 'products/'.$source->id.'/related?limit=3'))->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertCount(3, $response->json('data'));
        $this->assertSame(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'inventory_levels'))->count());

        foreach ($response->json('data') as $card) {
            $this->assertSame($expected[$card['id']], $card['variants'][0]['available']);
            $this->assertSame($expected[$card['id']], $card['variants'][0]['stock_quantity']);
        }
    }

    public function test_page_validation_accepts_semantic_source_and_keeps_existing_values(): void
    {
        $this->actingAsTenantRole('owner');
        SitePage::create([
            'slug' => 'about', 'title' => 'Trang', 'page_type' => 'content',
            'draft_data' => $this->pagePayload([]), 'published_data' => null,
            'draft_version' => 1, 'published_version' => null, 'published_at' => null,
        ]);
        $blocks = [];
        foreach (['category', 'latest', 'related', 'same_category', 'semantic'] as $index => $source) {
            $blocks[] = [
                'type' => 'ProductRelated',
                'props' => ['id' => 'r'.($index + 1), 'title' => 'Sản phẩm liên quan', 'source' => $source, 'limit' => 24],
            ];
        }
        $response = $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1, 'data' => $this->pagePayload($blocks),
        ])->assertOk();
        $response->assertJsonPath('data.draft_data.content.4.props.source', 'semantic');
        $response->assertJsonPath('data.draft_data.content.0.props.source', 'category');
        $response->assertJsonPath('data.draft_data.content.3.props.source', 'same_category');

        $invalid = $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 2,
            'data' => $this->pagePayload([[
                'type' => 'ProductRelated',
                'props' => ['id' => 'r6', 'source' => 'unknown', 'limit' => 8],
            ]]),
        ])->assertUnprocessable()->assertJsonValidationErrors('data');
        $this->assertStringContainsString('ProductRelated', (string) $invalid->json('errors.data.0'));
    }

    private function product(string $name, ?int $categoryId = null, bool $active = true, ?string $createdAt = null): Product
    {
        $product = Product::create([
            'name' => $name, 'slug' => 'sp-'.uniqid(), 'category_id' => $categoryId,
            'base_price' => 100000, 'is_active' => $active,
        ]);
        if ($createdAt !== null) {
            DB::table('products')->where('id', $product->id)->update(['created_at' => $createdAt]);
        }

        return $product;
    }

    private function embed(Product $product, array $vector, ?string $modelVersion = null, ?string $rawEmbedding = null): void
    {
        $now = now();
        DB::table('product_embeddings')->insert([
            'product_id' => $product->id, 'embedding' => $rawEmbedding ?? json_encode($vector),
            'content_hash' => hash('sha256', (string) $product->id),
            'model_version' => $modelVersion ?? (string) config('semantic-search.model'),
            'embedded_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function enableSemantic(): void
    {
        config([
            'semantic-search.enabled' => true, 'semantic-search.indexing_enabled' => true,
            'semantic-search.model' => 'embeddinggemma-300m-q4', 'semantic-search.dimensions' => 3,
        ]);
    }

    private function bindNoEmbedding(): void
    {
        $mock = Mockery::mock(EmbeddingService::class);
        $mock->shouldNotReceive('embedQuery');
        $mock->shouldNotReceive('embedProduct');
        $this->app->instance(EmbeddingService::class, $mock);
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private function pagePayload(array $blocks): array
    {
        return ['content' => $blocks, 'root' => ['props' => ['title' => 'Trang']]];
    }
}
