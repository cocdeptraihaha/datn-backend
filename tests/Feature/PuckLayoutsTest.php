<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\User;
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
