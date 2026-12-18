<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class PuckLayoutsTest extends TenantApiTestCase
{
    public function test_create_page_creates_an_empty_draft_for_layouts_and_content_pages(): void
    {
        $this->actingAsTenantRole('owner');

        $cases = [
            ['product-layout', 'Bố cục sản phẩm', 'product'],
            ['product-layout-category-12', 'Bố cục danh mục 12', 'product'],
            ['product-layout-product-34', 'Bố cục sản phẩm 34', 'product'],
            ['collection-layout', 'Bố cục bộ sưu tập', 'collection'],
            ['about-us', 'Giới thiệu mới', 'content'],
            ['shipping-policy', 'Chính sách giao hàng', 'policy'],
        ];

        foreach ($cases as [$slug, $title, $type]) {
            $response = $this->postJson($this->adminUrl('admin/site-pages'), [
                'slug' => $slug, 'title' => $title, 'page_type' => $type,
            ])->assertCreated();

            $response
                ->assertJsonPath('data.slug', $slug)
                ->assertJsonPath('data.title', $title)
                ->assertJsonPath('data.page_type', $type)
                ->assertJsonPath('data.draft_version', 1)
                ->assertJsonPath('data.published_version', null)
                ->assertJsonPath('data.published_at', null);
            $this->assertCount(0, $response->json('data.draft_data.content'));
            $this->assertSame([], $response->json('data.draft_data.root.props'));
        }

        $this->assertSame(6, SitePage::count());
    }

    public function test_create_page_rejects_invalid_slug_type_combinations_and_duplicates(): void
    {
        $this->actingAsTenantRole('owner');

        $invalid = [
            ['product-layout-wrong', 'product'], ['product-layout-0', 'product'],
            ['product-layout', 'collection'], ['collection-layout', 'product'],
            ['product-layout-product-7', 'content'], ['About_Us', 'content'],
        ];

        foreach ($invalid as [$slug, $type]) {
            $this->postJson($this->adminUrl('admin/site-pages'), [
                'slug' => $slug, 'title' => 'Trang', 'page_type' => $type,
            ])->assertUnprocessable()->assertJsonValidationErrors('slug');
        }

        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'home', 'title' => 'Trang chủ', 'page_type' => 'home',
        ])->assertUnprocessable()->assertJsonValidationErrors('page_type');

        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'product-layout', 'title' => 'Bố cục sản phẩm', 'page_type' => 'product',
        ])->assertCreated();
        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'product-layout', 'title' => 'Bố cục trùng', 'page_type' => 'product',
        ])->assertUnprocessable()->assertJsonValidationErrors('slug');
    }

    public function test_create_page_is_bound_to_the_tenant_site_page_permission(): void
    {
        $this->actingAsTenantRole('staff');
        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'about-us', 'title' => 'Giới thiệu', 'page_type' => 'content',
        ])->assertCreated();

        $this->actingAsTenantRole('owner');
        Sanctum::actingAs(User::factory()->create());

        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'contact-us', 'title' => 'Liên hệ', 'page_type' => 'content',
        ])->assertForbidden();
    }

    public function test_all_new_layout_blocks_validate_in_content_and_reused_grid_slots(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $blocks = [
            ['type' => 'ProductGallery', 'props' => ['id' => 'p1', 'layout' => 'main', 'ratio' => 'square', 'showThumbnails' => true]],
            ['type' => 'ProductHeading', 'props' => ['id' => 'p2', 'title' => 'Áo đỏ', 'showBrand' => true, 'showCategory' => true, 'align' => 'left']],
            ['type' => 'ProductPrice', 'props' => ['id' => 'p3', 'showCompareAtPrice' => true, 'showStock' => true]],
            ['type' => 'ProductVariants', 'props' => ['id' => 'p4', 'label' => 'Phân loại', 'showSku' => true]],
            ['type' => 'ProductPurchase', 'props' => ['id' => 'p5', 'showQuantity' => true, 'showBuyNow' => true, 'addLabel' => 'Thêm vào giỏ', 'buyLabel' => 'Mua ngay', 'showAssurance' => true]],
            ['type' => 'ProductDescription', 'props' => ['id' => 'p6', 'title' => 'Mô tả sản phẩm', 'emptyText' => 'Chưa có mô tả']],
            ['type' => 'ProductSpecs', 'props' => ['id' => 'p7', 'title' => 'Thông số', 'mode' => 'tabs', 'rows' => [['key' => 'brand', 'label' => 'Thương hiệu', 'group' => 'Thông số chung', 'hidden' => false]]]],
            ['type' => 'ProductReviews', 'props' => ['id' => 'p8', 'title' => 'Đánh giá sản phẩm']],
            ['type' => 'ProductRelated', 'props' => ['id' => 'p9', 'title' => 'Sản phẩm liên quan', 'source' => 'category', 'limit' => 8]],
            ['type' => 'CollectionListing', 'props' => ['id' => 'p10', 'title' => 'Sản phẩm', 'sort' => 'price_asc', 'showSidebar' => true, 'showSort' => true, 'perPage' => 12]],
            ['type' => 'StorySection', 'props' => ['id' => 'p11', 'eyebrow' => 'Câu chuyện', 'title' => 'Câu chuyện', 'description' => 'Nội dung', 'quote' => 'Trích dẫn', 'signature' => 'Đội ngũ', 'image' => null, 'imagePosition' => 'left', 'buttonLabel' => 'Tìm hiểu', 'buttonHref' => '/about', 'headingStyle' => 'sans']],
            ['type' => 'TeamSection', 'props' => ['id' => 'p12', 'title' => 'Đội ngũ', 'description' => 'Mô tả', 'columns' => '3', 'headingStyle' => 'sans', 'members' => [['name' => 'Lan', 'role' => 'Founder', 'bio' => 'Giới thiệu', 'photo' => null, 'href' => '/team']]]],
            ['type' => 'ContactSection', 'props' => ['id' => 'p13', 'title' => 'Liên hệ', 'description' => 'Mô tả', 'hours' => '8:00-17:00', 'note' => 'Ghi chú', 'buttonLabel' => 'Liên hệ', 'buttonHref' => '/contact', 'headingStyle' => 'sans', 'channels' => [['icon' => 'phone', 'label' => 'Điện thoại', 'value' => '0900000000', 'href' => '', 'note' => '']]]],
            ['type' => 'PolicySection', 'props' => ['id' => 'p14', 'title' => 'Chính sách', 'intro' => 'Giới thiệu', 'updatedLabel' => 'Cập nhật', 'showToc' => true, 'contactNote' => 'Ghi chú', 'contactLabel' => 'Liên hệ', 'contactHref' => '/contact', 'headingStyle' => 'sans', 'sections' => [['heading' => 'Giao hàng', 'body' => 'Toàn quốc']]]],
            ['type' => 'TimelineSection', 'props' => ['id' => 'p15', 'title' => 'Hành trình', 'description' => 'Mô tả', 'layout' => 'vertical', 'headingStyle' => 'sans', 'items' => [['period' => '2020', 'title' => 'Mở chi nhánh', 'description' => 'Bắt đầu', 'image' => null]]]],
            ['type' => 'StatsSection', 'props' => ['id' => 'p16', 'title' => 'Cam kết', 'description' => 'Mô tả', 'variant' => 'cards', 'columns' => '3', 'headingStyle' => 'sans', 'items' => [['icon' => 'truck', 'value' => 'Toàn quốc', 'label' => 'Giao hàng', 'note' => 'Theo chính sách']]]],
            ['type' => 'TestimonialsSection', 'props' => ['id' => 'p17', 'title' => 'Chia sẻ', 'description' => 'Mô tả', 'layout' => 'grid', 'columns' => '3', 'headingStyle' => 'sans', 'items' => [['quote' => 'Tuyệt', 'author' => 'Minh', 'role' => 'Khách hàng', 'avatar' => null]]]],
            ['type' => 'FaqCategories', 'props' => ['id' => 'p18', 'title' => 'Hỏi đáp', 'description' => 'Mô tả', 'openFirst' => true, 'headingStyle' => 'sans', 'categories' => [['name' => 'Vận chuyển', 'items' => [['question' => 'Bao lâu?', 'answer' => '2 ngày']]]]]],
            [
                'type' => 'GridSection',
                'props' => [
                    'id' => 'p19',
                    'preset' => 'halves',
                    'column1' => [
                        ['type' => 'ProductSpecs', 'props' => ['id' => 'p20', 'mode' => 'highlights']],
                        ['type' => 'FaqCategories', 'props' => ['id' => 'p21']],
                    ],
                    'column2' => [],
                ],
            ],
        ];

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->payload($blocks),
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonCount(19, 'data.draft_data.content')
            ->assertJsonPath('data.draft_data.content.18.type', 'GridSection')
            ->assertJsonPath('data.draft_data.content.18.props.column1.0.type', 'ProductSpecs')
            ->assertJsonPath('data.draft_data.content.18.props.column1.1.type', 'FaqCategories');
    }

    public function test_new_block_props_modes_and_links_are_type_checked(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $invalid = [
            ['ProductSpecs', ['mode' => 'carousel'], 'ProductSpecs'],
            ['ProductSpecs', ['rows' => 'not-a-list'], 'ProductSpecs'],
            ['ProductRelated', ['source' => 'unknown'], 'ProductRelated'],
            ['ProductRelated', ['limit' => 25], 'ProductRelated'],
            ['ProductGallery', ['layout' => 'masonry'], 'ProductGallery'],
            ['ProductGallery', ['showThumbnails' => 'yes'], 'ProductGallery'],
            ['FaqCategories', ['categories' => 'not-a-list'], 'FaqCategories'],
            ['FaqCategories', ['categories' => [['items' => [['question' => 123]]]]], 'FaqCategories'],
            ['StorySection', ['buttonHref' => 'javascript:alert(1)'], 'Liên kết'],
            ['HeroSection', ['buttonHref' => ['/bad']], 'Liên kết'],
        ];

        foreach ($invalid as [$type, $props, $expectedMessage]) {
            $response = $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
                'expected_version' => 1,
                'data' => $this->payload([['type' => $type, 'props' => $props]]),
            ])->assertUnprocessable()->assertJsonValidationErrors('data');

            $this->assertStringContainsString($expectedMessage, (string) $response->json('errors.data.0'));
        }
    }

    public function test_new_block_media_is_tenant_scoped_and_hydrated_server_side(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $media = Media::create([
            'disk' => 'public',
            'path' => 'media/story.jpg',
            'url' => 'http://cdn.test/media/story.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 12,
            'alt_text' => 'Ảnh câu chuyện',
        ]);

        $response = $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->payload([
                [
                    'type' => 'StorySection',
                    'props' => [
                        'title' => 'Câu chuyện',
                        'image' => ['mediaId' => $media->id, 'alt' => 'Ảnh', 'url' => 'https://evil.test/injected.jpg'],
                    ],
                ],
                [
                    'type' => 'TeamSection',
                    'props' => ['members' => [['name' => 'Lan', 'photo' => ['mediaId' => $media->id, 'alt' => 'Mốc']]]],
                ],
            ]),
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_data.content.0.props.image.media.url', 'http://cdn.test/media/story.jpg')
            ->assertJsonPath('data.draft_data.content.0.props.image.media.alt_text', 'Ảnh câu chuyện')
            ->assertJsonPath('data.draft_data.content.1.props.members.0.photo.media.url', 'http://cdn.test/media/story.jpg')
            ->assertJsonMissingPath('data.draft_data.content.0.props.image.url');

        $response->assertJsonPath('data.draft_data.content.0.props.image.mediaId', $media->id);

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 2,
            'data' => $this->payload([[
                'type' => 'TeamSection',
                'props' => ['members' => [['name' => 'Lan', 'photo' => ['mediaId' => 999999, 'alt' => 'Lỗi']]]],
            ]]),
        ])->assertUnprocessable()->assertJsonValidationErrors('data');
    }

    public function test_publish_stores_version_snapshots_and_versions_lists_them(): void
    {
        $this->actingAsTenantRole('owner');

        $base = $this->adminUrl('admin/site-pages/product-layout');

        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'product-layout', 'title' => 'Bố cục sản phẩm', 'page_type' => 'product',
        ])->assertCreated();

        $this->getJson($base.'/versions')->assertOk()->assertExactJson(['data' => []]);
        $this->putJson($base.'/draft', [
            'expected_version' => 1, 'data' => $this->payload([['type' => 'ProductHeading', 'props' => ['id' => 'b1']]]),
        ])->assertOk();
        $this->postJson($base.'/publish', ['expected_version' => 2])->assertOk()->assertJsonPath('data.published_version', 2);

        $first = $this->getJson($base.'/versions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.version', 2);
        $this->assertSame(['version', 'published_at'], array_keys($first->json('data.0')));
        $this->assertIsString($first->json('data.0.published_at'));

        $this->putJson($base.'/draft', [
            'expected_version' => 2, 'data' => $this->payload([['type' => 'ProductPrice', 'props' => ['id' => 'b2']]]),
        ])->assertOk();
        $this->postJson($base.'/publish', ['expected_version' => 3])->assertOk()->assertJsonPath('data.published_version', 3);
        $this->getJson($base.'/versions')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.version', 3)->assertJsonPath('data.1.version', 2);
    }

    public function test_restore_version_only_updates_the_draft_and_checks_version_and_existence(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $base = $this->adminUrl('admin/site-pages/product-layout-product-5');

        $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'product-layout-product-5', 'title' => 'Bố cục sản phẩm 5', 'page_type' => 'product',
        ])->assertCreated();

        $this->putJson($base.'/draft', ['expected_version' => 1, 'title' => 'Bản một', 'data' => $this->payload([['type' => 'ProductHeading', 'props' => ['id' => 'b1', 'title' => 'Bản một']]])])->assertOk();
        $this->postJson($base.'/publish', ['expected_version' => 2])->assertOk();

        $this->putJson($base.'/draft', ['expected_version' => 2, 'title' => 'Bản hai', 'data' => $this->payload([['type' => 'ProductPrice', 'props' => ['id' => 'b2', 'title' => 'Bản hai']]])])->assertOk();
        $this->postJson($base.'/publish', ['expected_version' => 3])->assertOk();

        $this->putJson($base.'/draft', ['expected_version' => 3, 'title' => 'Bản ba', 'data' => $this->payload([['type' => 'ProductPrice', 'props' => ['id' => 'b3', 'title' => 'Bản ba']]])])->assertOk();

        $this->postJson($base.'/versions/2/restore', ['expected_version' => 4])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 5)
            ->assertJsonPath('data.title', 'Bản một')
            ->assertJsonPath('data.draft_data.content.0.type', 'ProductHeading')
            ->assertJsonPath('data.published_version', 3);

        $this->getJson($this->tenantUrl($domain, 'site-pages/product-layout-product-5'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Bản hai')
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản hai');

        $this->postJson($base.'/versions/3/restore', ['expected_version' => 4])->assertStatus(409)->assertJsonPath('current_version', 5);
        $this->postJson($base.'/versions/999/restore', ['expected_version' => 5])->assertNotFound();
        $this->postJson($base.'/publish', ['expected_version' => 5])->assertOk()->assertJsonPath('data.published_version', 5);
        $this->getJson($base.'/versions')->assertOk()->assertJsonPath('data.0.version', 5);

        $productBlocks = [
            ['type' => 'ProductGallery', 'props' => ['id' => 'g1', 'title' => '', 'layout' => 'carousel', 'aspectRatio' => 'square', 'showThumbnails' => true, 'showZoom' => false]],
            ['type' => 'ProductGallery', 'props' => ['id' => 'g2', 'layout' => 'grid', 'aspectRatio' => 'portrait', 'showThumbnails' => false, 'showZoom' => true]],
            ['type' => 'ProductGallery', 'props' => ['id' => 'g3', 'layout' => 'stacked']],
            ['type' => 'ProductRelated', 'props' => ['id' => 'r1', 'title' => 'Sản phẩm liên quan', 'source' => 'same_category', 'limit' => 8, 'columns' => 4, 'showPrice' => true]],
            ['type' => 'ProductRelated', 'props' => ['id' => 'r2', 'source' => 'related', 'limit' => 24]],
            ['type' => 'ProductRelated', 'props' => ['id' => 'r3', 'source' => 'latest', 'limit' => 1]],
        ];

        $this->putJson($base.'/draft', [
            'expected_version' => 5, 'data' => $this->payload($productBlocks),
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 6)
            ->assertJsonPath('data.draft_data.content.0.props.layout', 'carousel')
            ->assertJsonPath('data.draft_data.content.1.props.layout', 'grid')
            ->assertJsonPath('data.draft_data.content.2.props.layout', 'stacked')
            ->assertJsonPath('data.draft_data.content.3.props.source', 'same_category')
            ->assertJsonPath('data.draft_data.content.3.props.limit', 8)
            ->assertJsonPath('data.draft_data.content.4.props.source', 'related')
            ->assertJsonPath('data.draft_data.content.4.props.limit', 24)
            ->assertJsonPath('data.draft_data.content.5.props.source', 'latest')
            ->assertJsonPath('data.draft_data.content.5.props.limit', 1);

        $this->postJson($base.'/publish', ['expected_version' => 6])
            ->assertOk()
            ->assertJsonPath('data.published_version', 6);

        $this->getJson($this->tenantUrl($domain, 'site-pages/product-layout-product-5'))
            ->assertOk()
            ->assertJsonPath('data.published_data.content.0.props.layout', 'carousel')
            ->assertJsonPath('data.published_data.content.2.props.layout', 'stacked')
            ->assertJsonPath('data.published_data.content.3.props.source', 'same_category')
            ->assertJsonPath('data.published_data.content.4.props.source', 'related')
            ->assertJsonPath('data.published_data.content.4.props.limit', 24);
    }

    public function test_product_layout_resolves_product_then_category_then_shop_and_skips_drafts_and_empty_snapshots(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Áo', 'slug' => 'ao']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Áo đỏ', 'slug' => 'ao-do', 'base_price' => 100000, 'is_active' => true,
        ]);
        $inactive = Product::create([
            'category_id' => $category->id, 'name' => 'Áo ngừng bán', 'slug' => 'ao-ngung-ban', 'base_price' => 100000, 'is_active' => false,
        ]);

        $layout = fn (string $slug, array $blocks) => SitePage::create([
            'slug' => $slug, 'title' => $slug, 'page_type' => 'product',
            'draft_data' => $this->payload($blocks), 'published_data' => $this->payload($blocks),
            'draft_version' => 1, 'published_version' => 1, 'published_at' => now(),
        ]);

        $url = $this->tenantUrl($domain, 'product-layout/'.$product->id);
        $assertSlug = function (?string $slug) use ($url): void {
            $response = $this->getJson($url)->assertOk();
            if ($slug === null) {
                $response->assertExactJson(['data' => null]);
            } else {
                $response->assertJsonPath('data.slug', $slug);
            }
        };

        $assertSlug(null);
        $this->getJson($this->tenantUrl($domain, 'product-layout/'.$inactive->id))->assertOk()->assertExactJson(['data' => null]);

        $shop = SitePage::create([
            'slug' => 'product-layout', 'title' => 'Nháp', 'page_type' => 'product',
            'draft_data' => $this->payload([['type' => 'ProductHeading', 'props' => ['id' => 's0']]]),
            'published_data' => null, 'draft_version' => 1, 'published_version' => null, 'published_at' => null,
        ]);
        $assertSlug(null);

        $shop->update([
            'published_data' => $this->payload([['type' => 'ProductHeading', 'props' => ['id' => 'shop']]]),
            'published_version' => 1, 'published_at' => now(),
        ]);
        $assertSlug('product-layout');

        $categoryPage = $layout('product-layout-category-'.$category->id, []);
        $assertSlug('product-layout');

        $categoryPage->update(['published_data' => $this->payload([['type' => 'ProductPrice', 'props' => ['id' => 'cat']]])]);
        $assertSlug('product-layout-category-'.$category->id);

        $productPage = $layout('product-layout-product-'.$product->id, []);
        $assertSlug('product-layout-category-'.$category->id);

        $productPage->update(['published_data' => $this->payload([['type' => 'ProductVariants', 'props' => ['id' => 'prod']]])]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.slug', 'product-layout-product-'.$product->id)
            ->assertJsonPath('data.published_data.content.0.type', 'ProductVariants');
        $this->getJson($this->tenantUrl($domain, 'product-layout/ao-do'))->assertOk()
            ->assertJsonPath('data.slug', 'product-layout-product-'.$product->id);

        $productPage->update([
            'draft_data' => $this->payload([['type' => 'ProductReviews', 'props' => ['id' => 'draft']]]),
            'draft_version' => 2,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.published_data.content.0.type', 'ProductVariants');
    }

    public function test_responses_keep_puck_object_and_list_shapes(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $product = Product::create(['name' => 'SP', 'slug' => 'sp', 'base_price' => 1000, 'is_active' => true]);

        $created = $this->postJson($this->adminUrl('admin/site-pages'), [
            'slug' => 'product-layout', 'title' => 'Bố cục', 'page_type' => 'product',
        ])->assertCreated();
        $createdData = $this->assertPuckRootShape($created, 'draft_data');
        $this->assertIsArray($createdData->content);

        $draft = $this->putJson($this->adminUrl('admin/site-pages/product-layout/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [
                    ['type' => 'RichTextSection', 'props' => (object) []],
                    ['type' => 'GridSection', 'props' => [
                        'preset' => 'halves',
                        'column1' => [['type' => 'FaqCategories', 'props' => (object) []]],
                        'column2' => [],
                    ]],
                ],
                'root' => ['props' => (object) []],
                'zones' => (object) [],
            ],
        ])->assertOk();

        $draftData = $this->assertPuckRootShape($draft, 'draft_data');
        $this->assertInstanceOf(\stdClass::class, $draftData->content[0]->props);
        $grid = $draftData->content[1]->props;
        $this->assertInstanceOf(\stdClass::class, $grid);
        $this->assertIsArray($grid->column1);
        $this->assertInstanceOf(\stdClass::class, $grid->column1[0]->props);
        $this->assertIsArray($grid->column2);
        $this->assertInstanceOf(\stdClass::class, $draftData->zones);

        $show = $this->getJson($this->adminUrl('admin/site-pages/product-layout'))->assertOk();
        $this->assertPuckRootShape($show, 'draft_data');

        $withZone = $this->putJson($this->adminUrl('admin/site-pages/product-layout/draft'), [
            'expected_version' => 2,
            'data' => [
                'content' => [['type' => 'ProductHeading', 'props' => (object) []]],
                'root' => ['props' => (object) []],
                'zones' => ['hero-slot' => [['type' => 'FaqCategories', 'props' => (object) []]]],
            ],
        ])->assertOk();

        $zoneData = $this->assertPuckRootShape($withZone, 'draft_data');
        $this->assertInstanceOf(\stdClass::class, $zoneData->content[0]->props);
        $this->assertInstanceOf(\stdClass::class, $zoneData->zones);
        $this->assertIsArray($zoneData->zones->{'hero-slot'});
        $this->assertInstanceOf(\stdClass::class, $zoneData->zones->{'hero-slot'}[0]->props);

        $this->postJson($this->adminUrl('admin/site-pages/product-layout/publish'), ['expected_version' => 3])->assertOk();

        $public = $this->getJson($this->tenantUrl($domain, 'site-pages/product-layout'))->assertOk();
        $publicData = $this->assertPuckRootShape($public, 'published_data');
        $this->assertInstanceOf(\stdClass::class, $publicData->content[0]->props);
        $this->assertInstanceOf(\stdClass::class, $publicData->zones);
        $this->assertIsArray($publicData->zones->{'hero-slot'});

        $layout = $this->getJson($this->tenantUrl($domain, 'product-layout/'.$product->id))->assertOk();
        $this->assertPuckRootShape($layout, 'published_data');

        $this->putJson($this->adminUrl('admin/site-pages/product-layout/draft'), [
            'expected_version' => 3, 'title' => 'Bản mới', 'data' => $this->payload([]),
        ])->assertOk();
        $restored = $this->postJson($this->adminUrl('admin/site-pages/product-layout/versions/3/restore'), ['expected_version' => 4])->assertOk();
        $restoredData = $this->assertPuckRootShape($restored, 'draft_data');
        $this->assertInstanceOf(\stdClass::class, $restoredData->content[0]->props);
        $this->assertInstanceOf(\stdClass::class, $restoredData->zones);
    }

    private function assertPuckRootShape(TestResponse $response, string $field): object
    {
        $data = $this->decodeRaw($response)->data->{$field};

        $this->assertInstanceOf(\stdClass::class, $data->root->props);
        $this->assertIsArray($data->content);

        return $data;
    }

    private function decodeRaw(TestResponse $response): object
    {
        return json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR);
    }

    public function test_legacy_published_page_gets_a_snapshot_for_versions_and_restore(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about', [
            'title' => 'Bản cũ',
            'published_title' => 'Cũ',
            'draft_data' => $this->payload([['type' => 'RichTextSection', 'props' => ['id' => 'd1', 'title' => 'Nháp']]]),
            'published_data' => $this->payload([['type' => 'RichTextSection', 'props' => ['id' => 'p1', 'title' => 'Cũ']]]),
            'draft_version' => 2,
            'published_version' => 1,
        ]);

        $this->getJson($this->adminUrl('admin/site-pages/about/versions'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.version', 1);

        $this->postJson($this->adminUrl('admin/site-pages/about/versions/1/restore'), ['expected_version' => 2])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 3)
            ->assertJsonPath('data.title', 'Cũ')
            ->assertJsonPath('data.draft_data.content.0.props.title', 'Cũ')
            ->assertJsonPath('data.published_version', 1);
    }

    private function page(string $slug, array $overrides = []): SitePage
    {
        return SitePage::create(array_merge([
            'slug' => $slug,
            'title' => 'Trang',
            'page_type' => 'content',
            'draft_data' => $this->payload([]),
            'published_data' => $this->payload([]),
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ], $overrides));
    }

    private function payload(array $blocks, string $title = 'Trang'): array
    {
        return [
            'content' => $blocks,
            'root' => ['props' => ['title' => $title]],
        ];
    }
}
