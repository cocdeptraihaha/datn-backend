<?php

namespace Tests\Feature\Fashion;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\Tenant;
use App\Services\Fashion\FashionPages;
use App\Services\SitePage\SitePageService;
use Database\Factories\TenantFactory;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TenantApiTestCase;

class FashionPagesTest extends TenantApiTestCase
{
    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public static function shops(): array
    {
        return [
            ['nep-studio', 'Mặc nhẹ những ngày nắng', '#F7F1E6', 'PromoBanner', 'stacked', 'serif'],
            ['nhip-daily', 'Từ phố đến sân tập', '#0B0F17', 'CollectionListing', 'carousel', 'sans'],
        ];
    }

    #[DataProvider('shops')]
    public function test_build_publishes_distinct_valid_pages_and_is_idempotent(
        string $shop,
        string $heroTitle,
        string $background,
        string $collectionFirstBlock,
        string $galleryLayout,
        string $aboutHeadingStyle,
    ): void {
        $this->startTenant();
        $productIds = $this->seedCatalog();
        $urls = $this->bannerUrls($shop);

        app(FashionPages::class)->build($shop, $urls);

        $pages = SitePage::query()->get()->keyBy('slug');
        $expectedSlugs = [
            'home', 'collection-layout', 'product-layout', 'about', 'size-guide',
            'shipping-policy', 'return-policy', 'privacy-policy',
        ];

        foreach ($productIds as $productId) {
            $expectedSlugs[] = 'product-layout-product-'.$productId;
        }

        $actualSlugs = $pages->keys()->map(fn ($slug) => (string) $slug)->all();
        sort($expectedSlugs);
        sort($actualSlugs);
        $this->assertSame($expectedSlugs, $actualSlugs);

        foreach ($pages as $page) {
            $this->assertNotNull($page->published_version, $page->slug.' must be published');
            $this->assertNotNull($page->published_at, $page->slug.' must have published_at');
            $this->assertEquals($page->draft_data, $page->published_data, $page->slug.' draft and published differ');
            $this->assertArrayHasKey('_fashionPages', $page->published_data['root']['props']);
        }

        $home = $pages['home'];
        $this->assertSame('home', $home->page_type);
        $this->assertSame($background, $home->published_data['root']['props']['theme']['background']);
        $this->assertCount(1, $home->published_data['root']['props']['storefrontBanners']);
        $this->assertSame('above-header', $home->published_data['root']['props']['storefrontBanners'][0]['placement']);

        $hero = collect($home->published_data['content'])->firstWhere('type', 'HeroSection');
        $this->assertNotNull($hero);
        $this->assertSame($heroTitle, $hero['props']['title']);
        $this->assertArrayNotHasKey('media', $hero['props']['image']);

        $homeJson = json_encode($home->published_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $homeHrefs = $this->collectHrefs($home->published_data);
        $this->assertNull(collect($home->published_data['content'])->firstWhere('type', 'CategoryGrid'));
        $this->assertStringNotContainsString('Miễn phí', $homeJson);
        $this->assertSame([], $home->published_data['zones']);

        foreach ($this->collectBlocksByType($home->published_data, 'GridSection') as $grid) {
            foreach (['column1', 'column2', 'column3', 'column4'] as $slot) {
                $this->assertArrayHasKey($slot, $grid['props']);
                $this->assertIsArray($grid['props'][$slot]);
            }

            $this->assertIsInt($grid['props']['activeColumns']);
        }

        foreach ($this->collectBlocksByType($home->published_data, 'ProductGrid') as $productGridBlock) {
            $this->assertArrayHasKey('categorySlug', $productGridBlock['props']);
            $categorySlug = $productGridBlock['props']['categorySlug'];
            $this->assertTrue($categorySlug === null || (is_string($categorySlug) && $categorySlug !== ''));
        }

        foreach (['ao-thuong-ngay', 'so-mi-va-ao-kieu', 'ao-khoac', 'quan', 'do-mac-nha-va-van-dong'] as $topSlug) {
            $this->assertContains('/collections/'.$topSlug, $homeHrefs);
        }

        $topLevelIds = collect($home->published_data['content'])
            ->map(fn ($block) => $block['props']['id'] ?? null)
            ->all();

        if ($shop === 'nep-studio') {
            $this->assertSame(
                '/products/e475647-000',
                $this->findBlockById($home->published_data, 'nep-home-promo1')['props']['buttonHref']
            );
            $this->assertSame(
                '/products/e475647-000',
                $this->findBlockById($pages['collection-layout']->published_data, 'nep-collection-promo')['props']['buttonHref']
            );
            $this->assertNull($this->findBlockById($home->published_data, 'nep-home-look-grid'));
            $this->assertNull($this->findBlockById($home->published_data, 'nep-home-look-row'));
            $this->assertContains('nep-home-linen', $topLevelIds);
            $this->assertContains('nep-home-looks', $topLevelIds);

            $linen = $this->findBlockById($home->published_data, 'nep-home-linen');
            $this->assertSame('so-mi-dai-tay', $linen['props']['categorySlug']);
            $this->assertSame(4, $linen['props']['limit']);
            $this->assertNull($this->findBlockById($home->published_data, 'nep-home-new')['props']['categorySlug']);
            $this->assertSame(3, $this->findBlockById($home->published_data, 'nep-studio-home-category-grid-main')['props']['activeColumns']);
            $this->assertSame(2, $this->findBlockById($home->published_data, 'nep-studio-home-category-grid-more')['props']['activeColumns']);

            $looks = $this->findBlockById($home->published_data, 'nep-home-looks');
            $this->assertSame('ImageGallery', $looks['type']);
            $this->assertSame('grid', $looks['props']['layout']);
            $this->assertSame('portrait', $looks['props']['ratio']);
            $this->assertCount(3, $looks['props']['images']);

            foreach ($looks['props']['images'] as $image) {
                $this->assertGreaterThan(0, $image['mediaId']);
            }
        } else {
            $this->assertSame(
                '/collections/ao-gio',
                $this->findBlockById($home->published_data, 'nhip-home-promo1')['props']['buttonHref']
            );
            $this->assertSame(
                '/collections/ao-the-thao',
                $this->findBlockById($home->published_data, 'nhip-home-promo2')['props']['buttonHref']
            );
            $this->assertNull($this->findBlockById($home->published_data, 'nhip-home-needs-grid'));
            $this->assertContains('nhip-home-jackets', $topLevelIds);
            $this->assertContains('nhip-home-active', $topLevelIds);

            $jackets = $this->findBlockById($home->published_data, 'nhip-home-jackets');
            $this->assertSame('ProductGrid', $jackets['type']);
            $this->assertSame('ao-gio', $jackets['props']['categorySlug']);
            $this->assertSame(4, $jackets['props']['limit']);

            $active = $this->findBlockById($home->published_data, 'nhip-home-active');
            $this->assertSame('ProductGrid', $active['type']);
            $this->assertSame('ao-the-thao', $active['props']['categorySlug']);
            $this->assertSame(4, $active['props']['limit']);
            $this->assertSame(2, $this->findBlockById($home->published_data, 'nhip-home-promo-grid')['props']['activeColumns']);
            $this->assertSame(3, $this->findBlockById($home->published_data, 'nhip-daily-home-category-grid-main')['props']['activeColumns']);

            $looks = $this->findBlockById($home->published_data, 'nhip-home-looks');
            $this->assertSame('featured', $looks['props']['layout']);
            $this->assertSame('portrait', $looks['props']['ratio']);
            $this->assertCount(3, $looks['props']['images']);

            foreach ($looks['props']['images'] as $image) {
                $this->assertGreaterThan(0, $image['mediaId']);
            }
        }

        $productSpecs = $this->findBlockById($pages['product-layout']->published_data, $shop.'-product-specs');
        $this->assertSame('material', $productSpecs['props']['rows'][0]['key']);
        $this->assertSame('Chất liệu', $productSpecs['props']['rows'][0]['label']);

        $this->assertSame(
            $collectionFirstBlock,
            $pages['collection-layout']->published_data['content'][0]['type']
        );

        $productGrid = $pages['product-layout']->published_data['content'][0];
        $this->assertSame('GridSection', $productGrid['type']);
        $this->assertSame('column2', $productGrid['props']['stickyColumn']);
        $gallery = $productGrid['props']['column1'][0];
        $this->assertSame('ProductGallery', $gallery['type']);
        $this->assertSame($galleryLayout, $gallery['props']['layout']);

        $aboutStory = $pages['about']->published_data['content'][0];
        $this->assertSame('StorySection', $aboutStory['type']);
        $this->assertSame($aboutHeadingStyle, $aboutStory['props']['headingStyle']);

        $this->assertSame($productIds, Product::query()->orderBy('id')->pluck('id')->all());
        foreach ($productIds as $productId) {
            $page = $pages->get('product-layout-product-'.$productId);
            $this->assertNotNull($page);
            $this->assertSame('product', $page->page_type);
        }

        $this->assertSame(6, Media::query()->count());
        $this->assertLinksResolve();

        $publicHome = app(SitePageService::class)->publishedPage('home');
        $this->assertSame($urls[0], $publicHome['published_data']['content'][0]['props']['image']['media']['url']);

        $before = $this->pageSnapshot();
        $beforeMedia = Media::query()->orderBy('id')->pluck('url', 'id')->all();

        app(FashionPages::class)->build($shop, $urls);

        $this->assertEquals($before, $this->pageSnapshot());
        $this->assertSame($beforeMedia, Media::query()->orderBy('id')->pluck('url', 'id')->all());
    }

    public function test_build_reuses_existing_banner_media_by_url_and_fills_missing_records(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');

        $existing = Media::create([
            'disk' => 'public',
            'path' => 'existing/hero.webp',
            'url' => $urls[0],
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'alt_text' => 'Hero đã có',
        ]);

        app(FashionPages::class)->build('nep-studio', $urls);

        $this->assertSame(6, Media::query()->count());
        $this->assertSame(
            $existing->id,
            SitePage::query()->where('slug', 'home')->firstOrFail()->published_data['content'][0]['props']['image']['mediaId']
        );

        $paths = Media::query()->whereKeyNot($existing->id)->pluck('path')->all();
        foreach ($paths as $path) {
            $this->assertStringStartsWith('fashion-demo/nep-studio/banners/', $path);
            $this->assertStringEndsWith('.webp', $path);
        }
    }

    public function test_build_replaces_untouched_seeder_default_pages_but_keeps_unrelated_ones(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        app(TenantSitePageSeeder::class)->run();

        $this->assertSame('Trang chủ', SitePage::query()->where('slug', 'home')->value('title'));

        app(FashionPages::class)->build('nep-studio', $this->bannerUrls('nep-studio'));

        $home = SitePage::query()->where('slug', 'home')->firstOrFail();
        $hero = collect($home->published_data['content'])->firstWhere('type', 'HeroSection');
        $this->assertSame('Mặc nhẹ những ngày nắng', $hero['props']['title']);
        $this->assertArrayHasKey('_fashionPages', $home->published_data['root']['props']);
        $this->assertStringContainsString(
            'Thời gian xử lý',
            json_encode(SitePage::query()->where('slug', 'shipping-policy')->value('published_data'), JSON_UNESCAPED_UNICODE)
        );
        $this->assertSame('Liên hệ', SitePage::query()->where('slug', 'contact')->value('title'));
    }

    public function test_build_preserves_unpublished_drafts_and_manually_published_layouts(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');
        $service = app(SitePageService::class);

        app(FashionPages::class)->build('nep-studio', $urls);

        $home = SitePage::query()->where('slug', 'home')->firstOrFail();
        $homePublishedBefore = $home->published_data;
        $editedHome = $home->draft_data;
        $editedHome['content'][0]['props']['title'] = 'Tiêu đề nháp người dùng';
        $home = $service->saveDraft($home, $editedHome, (int) $home->draft_version, $home->title)->refresh();
        $homeDraftSnapshot = $home->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version']);

        $about = SitePage::query()->where('slug', 'about')->firstOrFail();
        $editedAbout = $about->draft_data;
        $editedAbout['content'][0]['props']['title'] = 'Câu chuyện chỉnh tay';
        $aboutDraft = $service->saveDraft($about, $editedAbout, (int) $about->draft_version, 'Tiêu đề giới thiệu chỉnh tay');
        $service->publish($aboutDraft, (int) $aboutDraft->draft_version);
        $aboutSnapshot = SitePage::query()->where('slug', 'about')->firstOrFail()
            ->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version']);

        app(FashionPages::class)->build('nep-studio', $urls);

        $homeAfter = SitePage::query()->where('slug', 'home')->firstOrFail();
        $this->assertSame(
            $homeDraftSnapshot,
            $homeAfter->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version'])
        );
        $this->assertEquals($homePublishedBefore, $homeAfter->published_data);
        $this->assertSame(
            $aboutSnapshot,
            SitePage::query()->where('slug', 'about')->firstOrFail()
                ->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version'])
        );
    }

    public function test_r2_url_changes_update_unmodified_generated_layouts(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $localUrls = array_map(
            fn (string $key) => 'http://localhost:8000/storage/fashion-demo/nep-studio/'.$key.'.webp',
            FashionPages::BANNER_KEYS
        );
        app(FashionPages::class)->build('nep-studio', $localUrls);

        $service = app(SitePageService::class);
        $warmHome = $service->publishedPage('home');
        $this->assertSame($localUrls[0], $warmHome['published_data']['content'][0]['props']['image']['media']['url']);
        $versionBefore = (int) SitePage::query()->where('slug', 'home')->value('published_version');

        $r2Urls = array_map(
            fn (string $key) => 'https://cdn.r2.example.test/fashion-demo/nep-studio/'.$key.'.webp',
            FashionPages::BANNER_KEYS
        );
        app(FashionPages::class)->build('nep-studio', $r2Urls);

        $home = SitePage::query()->where('slug', 'home')->firstOrFail();
        $this->assertSame($versionBefore, (int) $home->published_version);
        $this->assertSame(
            $r2Urls[0],
            $service->publishedPage('home')['published_data']['content'][0]['props']['image']['media']['url']
        );
        $this->assertSame(
            $r2Urls[1],
            Media::query()->where('path', 'fashion-demo/nep-studio/banners/promo1.webp')->value('url')
        );

        $newHeroUrl = 'https://cdn2.r2.example.test/fashion-demo/nep-studio/hero.webp';
        $newHero = Media::create([
            'disk' => 'public',
            'path' => 'fashion-demo/nep-studio/r2/hero.webp',
            'url' => $newHeroUrl,
            'mime_type' => 'image/webp',
            'size_bytes' => 0,
            'alt_text' => 'Hero R2',
        ]);
        $replacementUrls = $r2Urls;
        $replacementUrls[0] = $newHeroUrl;

        app(FashionPages::class)->build('nep-studio', $replacementUrls);

        $home->refresh();
        $this->assertSame($newHero->id, $home->published_data['content'][0]['props']['image']['mediaId']);
        $this->assertGreaterThan($versionBefore, (int) $home->published_version);
        $this->assertArrayHasKey('_fashionPages', $home->published_data['root']['props']);
        $this->assertSame(
            $newHeroUrl,
            $service->publishedPage('home')['published_data']['content'][0]['props']['image']['media']['url']
        );
    }

    public function test_contact_copy_is_demo_only_and_collection_layout_matches_real_listing_route(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        app(FashionPages::class)->build('nhip-daily', $this->bannerUrls('nhip-daily'));

        $about = SitePage::query()->where('slug', 'about')->firstOrFail();
        $contact = collect($about->published_data['content'])->firstWhere('type', 'ContactSection');
        $this->assertNotNull($contact);
        $contactJson = json_encode($contact['props'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('demo', mb_strtolower($contactJson));
        $this->assertStringNotContainsString('1900', $contactJson);
        $this->assertDoesNotMatchRegularExpression('/\b0\d{9}\b/', $contactJson);
        $this->assertSame('Hỗ trợ trực tuyến (demo)', $contact['props']['hours']);

        $collection = SitePage::query()->where('slug', 'collection-layout')->firstOrFail();
        $listing = collect($collection->published_data['content'])->firstWhere('type', 'CollectionListing');
        $this->assertNotNull($listing);
        $this->assertSame(24, $listing['props']['limit']);
        $this->assertTrue($listing['props']['showFilters']);
        $this->assertTrue($listing['props']['showSort']);
        $this->assertTrue($listing['props']['showPagination']);
        $this->assertStringContainsString(
            '/collections/all',
            json_encode(
                SitePage::query()->where('slug', 'home')->firstOrFail()->published_data,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );
    }

    public function test_generated_layout_updates_apply_on_rerun_through_service(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');

        app(FashionPages::class)->build('nep-studio', $urls);
        $versionBefore = (int) SitePage::query()->where('slug', 'home')->value('published_version');

        Category::query()->where('slug', 'ao-khoac')->update(['name' => 'Áo khoác mới']);

        app(FashionPages::class)->build('nep-studio', $urls);

        $home = SitePage::query()->where('slug', 'home')->firstOrFail();
        $this->assertGreaterThan($versionBefore, (int) $home->published_version);
        $this->assertEquals($home->draft_data, $home->published_data);
        $this->assertArrayHasKey('_fashionPages', $home->published_data['root']['props']);
        $this->assertStringContainsString(
            'Áo khoác mới',
            json_encode($home->published_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    public function test_legacy_normalized_draft_with_old_fingerprint_is_upgraded_on_rerun(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');
        [$home, $oldFingerprint] = $this->seedLegacyNormalizedHome($urls);

        $this->assertArrayNotHasKey('zones', $home->published_data);
        $this->assertSame($oldFingerprint, $home->draft_data['root']['props']['_fashionPages']['fingerprint']);
        $this->assertNull($this->findBlockById($home->draft_data, 'nep-home-new')['props']['categorySlug']);
        $this->assertSame('', $this->findBlockById($home->published_data, 'nep-home-new')['props']['categorySlug']);

        app(FashionPages::class)->build('nep-studio', $urls);

        $home->refresh();
        $this->assertSame(4, (int) $home->draft_version);
        $this->assertSame(4, (int) $home->published_version);
        $this->assertEquals($home->draft_data, $home->published_data);
        $this->assertNotSame($oldFingerprint, $home->published_data['root']['props']['_fashionPages']['fingerprint']);
        $this->assertSame([], $home->published_data['zones']);
        $this->assertNull($this->findBlockById($home->published_data, 'nep-home-new')['props']['categorySlug']);
    }

    public function test_legacy_normalized_draft_with_actual_edit_is_preserved_on_rerun(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');
        [$home] = $this->seedLegacyNormalizedHome($urls);

        $editedDraft = $home->draft_data;
        $editedDraft['content'][0]['props']['title'] = 'Chỉnh tay sau chuẩn hóa';
        $publishedBefore = $home->published_data;

        SitePage::query()->where('slug', 'home')->firstOrFail()->forceFill([
            'draft_data' => $editedDraft,
        ])->save();

        app(FashionPages::class)->build('nep-studio', $urls);

        $home->refresh();
        $this->assertEquals($editedDraft, $home->draft_data);
        $this->assertEquals($publishedBefore, $home->published_data);
        $this->assertSame(3, (int) $home->draft_version);
        $this->assertSame(2, (int) $home->published_version);
    }

    public function test_custom_active_columns_is_preserved_as_a_manual_edit(): void
    {
        $this->startTenant();
        $this->seedCatalog();
        $urls = $this->bannerUrls('nep-studio');
        $service = app(SitePageService::class);

        app(FashionPages::class)->build('nep-studio', $urls);

        $home = SitePage::query()->where('slug', 'home')->firstOrFail();
        $draft = $home->draft_data;
        $gridIndex = null;

        foreach ($draft['content'] as $index => $block) {
            if (($block['props']['id'] ?? null) === 'nep-studio-home-category-grid-main') {
                $gridIndex = $index;
                break;
            }
        }

        $this->assertIsInt($gridIndex);
        $draft['content'][$gridIndex]['props']['activeColumns'] = 1;
        $home = $service->saveDraft($home, $draft, (int) $home->draft_version, $home->title)->refresh();
        $before = $home->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version']);

        app(FashionPages::class)->build('nep-studio', $urls);

        $home->refresh();
        $this->assertSame(
            $before,
            $home->only(['title', 'draft_data', 'draft_version', 'published_title', 'published_data', 'published_version'])
        );
        $this->assertSame(1, $this->findBlockById($home->draft_data, 'nep-studio-home-category-grid-main')['props']['activeColumns']);
        $this->assertSame(3, $this->findBlockById($home->published_data, 'nep-studio-home-category-grid-main')['props']['activeColumns']);
    }

    public function test_preferred_targets_fall_back_to_matching_products_when_collections_are_absent(): void
    {
        $this->startTenant();
        $outerwear = Category::create(['name' => 'Áo khoác', 'slug' => 'ao-khoac']);
        $active = Category::create(['name' => 'Đồ vận động', 'slug' => 'do-van-dong']);

        Product::create([
            'category_id' => $outerwear->id,
            'name' => 'Áo Gió Nhẹ',
            'slug' => 'e111111-000',
            'base_price' => 199000,
            'is_active' => true,
        ]);
        Product::create([
            'category_id' => $active->id,
            'name' => 'Áo Thể Thao Nhanh Khô',
            'slug' => 'e222222-000',
            'base_price' => 199000,
            'is_active' => true,
        ]);
        Product::create([
            'category_id' => $outerwear->id,
            'name' => 'Áo Sơ Mi Linen Khác',
            'slug' => 'e333333-000',
            'base_price' => 199000,
            'is_active' => true,
        ]);

        app(FashionPages::class)->build('nhip-daily', $this->bannerUrls('nhip-daily'));

        $nhipHome = SitePage::query()->where('slug', 'home')->firstOrFail();
        $this->assertSame(
            '/products/e111111-000',
            $this->findBlockById($nhipHome->published_data, 'nhip-home-promo1')['props']['buttonHref']
        );
        $this->assertSame(
            '/products/e222222-000',
            $this->findBlockById($nhipHome->published_data, 'nhip-home-promo2')['props']['buttonHref']
        );
        $this->assertLinksResolve();

        app(FashionPages::class)->build('nep-studio', $this->bannerUrls('nep-studio'));

        $nepHome = SitePage::query()->where('slug', 'home')->firstOrFail();
        $this->assertSame(
            '/products/e333333-000',
            $this->findBlockById($nepHome->published_data, 'nep-home-promo1')['props']['buttonHref']
        );
        $this->assertLinksResolve();
    }

    public function test_build_rejects_invalid_arguments_without_writing(): void
    {
        $this->startTenant();
        $urls = $this->bannerUrls('nep-studio');
        $calls = [
            fn () => app(FashionPages::class)->build('unknown-shop', $urls),
            fn () => app(FashionPages::class)->build('nep-studio', array_slice($urls, 0, 5)),
            fn () => app(FashionPages::class)->build('nep-studio', array_merge(array_fill(0, 5, $urls[0]), [''])),
            fn () => app(FashionPages::class)->build('nep-studio', array_merge(array_fill(0, 5, $urls[0]), [123])),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, SitePage::query()->count());
        $this->assertSame(0, Media::query()->count());
    }

    private function startTenant(): Tenant
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        tenancy()->initialize($tenant);

        return $tenant;
    }

    /**
     * @return array<int, int>
     */
    private function seedCatalog(): array
    {
        $topLevel = [
            ['ao-thuong-ngay', 'Áo thường ngày'],
            ['so-mi-va-ao-kieu', 'Sơ mi và áo kiểu'],
            ['ao-khoac', 'Áo khoác'],
            ['quan', 'Quần'],
            ['do-mac-nha-va-van-dong', 'Đồ mặc nhà và vận động'],
        ];
        $parents = [];

        foreach ($topLevel as [$slug, $name]) {
            $parents[$slug] = Category::create(['name' => $name, 'slug' => $slug]);
        }

        $children = [
            ['ao-thun-ngan-tay', 'Áo thun thường ngày', 'ao-thuong-ngay', 'e470143-000', 'Áo Thun Vải Dệt Mềm Giả Lông Cừu Cổ Tròn'],
            ['so-mi-dai-tay', 'Sơ mi dài tay', 'so-mi-va-ao-kieu', 'e475647-000', 'Áo Sơ Mi Vải Linen Cao Cấp'],
            ['ao-gio', 'Áo gió', 'ao-khoac', 'e481602-000', 'Áo Parka Hai Mặt'],
            ['jeans', 'Jeans', 'quan', 'e480740-000', 'Quần Jeans Baggy Ống Cong Barrel'],
            ['ao-the-thao', 'Áo thể thao', 'do-mac-nha-va-van-dong', 'e482305-000', 'DRY-EX Áo Polo'],
        ];
        $productIds = [];

        foreach ($children as [$slug, $name, $parentSlug, $productSlug, $productName]) {
            $child = Category::create([
                'name' => $name,
                'slug' => $slug,
                'parent_id' => $parents[$parentSlug]->id,
            ]);
            $product = Product::create([
                'category_id' => $child->id,
                'name' => $productName,
                'slug' => $productSlug,
                'base_price' => 399000,
                'is_active' => true,
            ]);
            $productIds[] = (int) $product->id;
        }

        return $productIds;
    }

    /**
     * @param  array<int, string>  $urls
     * @return array{0: SitePage, 1: string}
     */
    private function seedLegacyNormalizedHome(array $urls): array
    {
        app(FashionPages::class)->build('nep-studio', $urls);
        $page = SitePage::query()->where('slug', 'home')->firstOrFail();
        $canonical = $page->published_data;
        $title = (string) $page->title;

        $legacyData = $this->legacyShapeForTest($this->stripMarkerForTest($canonical));
        $oldFingerprint = $this->oldFingerprintForTest($legacyData);
        $oldMarker = ['version' => 1, 'fingerprint' => $oldFingerprint, 'title' => $title];

        $legacyWithMarker = $legacyData;
        $legacyWithMarker['root']['props']['_fashionPages'] = $oldMarker;

        $normalizedWithOldMarker = $this->stripMarkerForTest($canonical);
        $normalizedWithOldMarker['root']['props']['_fashionPages'] = $oldMarker;

        $page->forceFill([
            'draft_data' => $normalizedWithOldMarker,
            'published_data' => $legacyWithMarker,
            'draft_version' => 3,
            'published_version' => 2,
        ])->save();

        return [$page->refresh(), $oldFingerprint];
    }

    private function stripMarkerForTest(array $data): array
    {
        unset($data['root']['props']['_fashionPages']);

        return $data;
    }

    private function legacyShapeForTest(array $data): array
    {
        $data = $this->mapBlocksForTest($data, function (string $type, array $props): array {
            if ($type === 'GridSection') {
                unset($props['activeColumns']);

                foreach (['column1', 'column2', 'column3', 'column4'] as $slot) {
                    if (array_key_exists($slot, $props) && $props[$slot] === []) {
                        unset($props[$slot]);
                    }
                }
            }

            if ($type === 'ProductGrid') {
                $slug = $props['categorySlug'] ?? null;

                if (! is_string($slug) || $slug === '') {
                    $props['categorySlug'] = '';
                }
            }

            return $props;
        });

        if (array_key_exists('zones', $data) && $data['zones'] === []) {
            unset($data['zones']);
        }

        return $data;
    }

    private function mapBlocksForTest(mixed $value, callable $transform): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (isset($value['type'], $value['props']) && is_string($value['type']) && is_array($value['props'])) {
            $value['props'] = $transform($value['type'], $value['props']);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->mapBlocksForTest($item, $transform);
            }
        }

        return $value;
    }

    private function oldFingerprintForTest(array $data): string
    {
        return hash(
            'sha256',
            json_encode(
                $this->canonicalizeForTest($data),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )
        );
    }

    private function canonicalizeForTest(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->canonicalizeForTest($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalizeForTest($item);
        }

        return $value;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function collectBlocksByType(mixed $value, string $type): array
    {
        if (! is_array($value)) {
            return [];
        }

        $blocks = [];

        if (($value['type'] ?? null) === $type && is_array($value['props'] ?? null)) {
            $blocks[] = $value;
        }

        foreach ($value as $item) {
            if (is_array($item)) {
                $blocks = array_merge($blocks, $this->collectBlocksByType($item, $type));
            }
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findBlockById(mixed $value, string $id): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (
            isset($value['type'], $value['props'])
            && is_array($value['props'])
            && ($value['props']['id'] ?? null) === $id
        ) {
            return $value;
        }

        foreach ($value as $item) {
            $found = $this->findBlockById($item, $id);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function bannerUrls(string $shop): array
    {
        return array_map(
            fn (string $key) => 'https://cdn.example.test/fashion-demo/'.$shop.'/'.$key.'.webp',
            FashionPages::BANNER_KEYS
        );
    }

    private function assertLinksResolve(): void
    {
        $categorySlugs = Category::query()->pluck('slug')->all();
        $productSlugs = Product::query()->pluck('slug')->all();
        $pageSlugs = SitePage::query()->pluck('slug')->all();
        $checked = 0;

        foreach (SitePage::query()->get() as $page) {
            foreach ($this->collectHrefs($page->published_data) as $href) {
                $checked++;

                if ($href === '/collections/all') {
                    continue;
                }

                if (str_starts_with($href, '/collections/')) {
                    $this->assertContains(substr($href, strlen('/collections/')), $categorySlugs, $href);

                    continue;
                }

                if (str_starts_with($href, '/products/')) {
                    $this->assertContains(substr($href, strlen('/products/')), $productSlugs, $href);

                    continue;
                }

                if (str_starts_with($href, '/policies/')) {
                    $this->assertContains(substr($href, strlen('/policies/')), $pageSlugs, $href);

                    continue;
                }

                $this->assertContains(ltrim($href, '/'), $pageSlugs, $href);
            }
        }

        $this->assertGreaterThan(10, $checked);
    }

    /**
     * @return array<int, string>
     */
    private function collectHrefs(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $hrefs = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && str_ends_with(strtolower($key), 'href') && is_string($item) && $item !== '') {
                $hrefs[] = $item;
            }

            if (is_array($item)) {
                $hrefs = array_merge($hrefs, $this->collectHrefs($item));
            }
        }

        return $hrefs;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pageSnapshot(): array
    {
        return SitePage::query()->orderBy('id')->get()->map(fn (SitePage $page) => [
            'slug' => $page->slug,
            'title' => $page->title,
            'page_type' => $page->page_type,
            'draft_version' => (int) $page->draft_version,
            'published_version' => (int) $page->published_version,
            'draft_data' => $page->draft_data,
            'published_data' => $page->published_data,
        ])->all();
    }
}
