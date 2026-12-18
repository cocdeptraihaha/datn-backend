<?php

namespace App\Services\Tenant;

use App\Exceptions\SitePageVersionConflict;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\SitePageVersion;
use App\Models\Tenant;
use App\Services\Platform\TemplateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SitePageService
{
    public const COMPONENT_TYPES = [
        'HeroSection',
        'RichTextSection',
        'ImageSection',
        'ProductGrid',
        'CategoryGrid',
        'BenefitsSection',
        'GridSection',
        'ProductSearch',
        'FaqSection',
        'ImageGallery',
        'PromoBanner',
        'IconCard',
        'CampaignBanner',
        'ProductGallery',
        'ProductHeading',
        'ProductPrice',
        'ProductVariants',
        'ProductPurchase',
        'ProductDescription',
        'ProductSpecs',
        'ProductReviews',
        'ProductRelated',
        'CollectionListing',
        'StorySection',
        'TeamSection',
        'ContactSection',
        'PolicySection',
        'TimelineSection',
        'StatsSection',
        'TestimonialsSection',
        'FaqCategories',
    ];

    public const MAX_BLOCKS = 100;

    public const MAX_PAYLOAD_BYTES = 1048576;

    public const MAX_DEPTH = 12;

    public const PAGE_TYPES = ['home', 'content', 'policy', 'product', 'collection'];

    public const CREATABLE_PAGE_TYPES = ['content', 'policy', 'product', 'collection'];

    public const SHOP_PRODUCT_LAYOUT_SLUG = 'product-layout';

    public const COLLECTION_LAYOUT_SLUG = 'collection-layout';

    public const PRODUCT_LAYOUT_CATEGORY_PREFIX = 'product-layout-category-';

    public const PRODUCT_LAYOUT_PRODUCT_PREFIX = 'product-layout-product-';

    public const PRODUCT_LAYOUT_SLUG_PATTERN = '/^product-layout(?:-(?:category|product)-[1-9][0-9]*)?$/';

    public const GENERIC_SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const GRID_SLOT_NAMES = ['column1', 'column2', 'column3', 'column4'];

    public const GRID_PRESETS = ['one', 'halves', 'third-left', 'third-right', 'thirds', 'quarters'];

    public const GRID_BREAKPOINTS = ['mobile', 'tablet', 'desktop'];

    public const ICON_MIME_TYPES = ['image/png', 'image/jpeg', 'image/jpg', 'image/webp'];

    public function listPages(): Collection
    {
        return SitePage::query()->orderBy('id')->get();
    }

    public function find(string $slug): SitePage
    {
        return SitePage::query()->where('slug', $slug)->firstOrFail();
    }

    public function createPage(string $slug, string $title, string $pageType): SitePage
    {
        $this->assertCreatableSlug($slug, $pageType);

        return DB::transaction(function () use ($slug, $title, $pageType) {
            if (SitePage::query()->where('slug', $slug)->exists()) {
                throw ValidationException::withMessages([
                    'slug' => ['Slug trang đã tồn tại.'],
                ]);
            }

            return SitePage::create([
                'slug' => $slug,
                'title' => $title,
                'page_type' => $pageType,
                'draft_data' => ['content' => [], 'root' => ['props' => []]],
                'draft_version' => 1,
            ]);
        });
    }

    public function versions(SitePage $page): Collection
    {
        $this->ensureCurrentPublishedSnapshot($page);

        return SitePageVersion::query()
            ->where('site_page_id', $page->id)
            ->orderByDesc('version')
            ->get();
    }

    private function ensureCurrentPublishedSnapshot(SitePage $page): void
    {
        if ($page->published_version === null || ! is_array($page->published_data)) {
            return;
        }

        SitePageVersion::query()->firstOrCreate(
            [
                'site_page_id' => $page->id,
                'version' => $page->published_version,
            ],
            [
                'title' => $page->published_title ?? $page->title,
                'data' => $page->published_data,
                'published_at' => $page->published_at ?? now(),
            ],
        );
    }

    public function restoreVersion(SitePage $page, int $version, int $expectedVersion): SitePage
    {
        return DB::transaction(function () use ($page, $version, $expectedVersion) {
            $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

            if ($locked->draft_version !== $expectedVersion) {
                throw new SitePageVersionConflict($locked->draft_version);
            }

            $this->ensureCurrentPublishedSnapshot($locked);

            $snapshot = SitePageVersion::query()
                ->where('site_page_id', $locked->id)
                ->where('version', $version)
                ->first();

            if ($snapshot === null) {
                throw new NotFoundHttpException('Phiên bản không tồn tại.');
            }

            $locked->draft_data = $this->sanitizePayload(is_array($snapshot->data) ? $snapshot->data : []);
            $locked->draft_version++;
            if (is_string($snapshot->title) && $snapshot->title !== '') {
                $locked->title = $snapshot->title;
            }
            $locked->save();

            return $locked;
        });
    }

    public function saveDraft(SitePage $page, array $data, int $expectedVersion, ?string $title = null): SitePage
    {
        $data = $this->sanitizePayload($data);
        $this->validatePayload($data, $page->slug);

        return DB::transaction(function () use ($page, $data, $expectedVersion, $title) {
            $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

            if ($locked->draft_version !== $expectedVersion) {
                throw new SitePageVersionConflict($locked->draft_version);
            }

            $locked->draft_data = $data;
            $locked->draft_version++;
            if ($title !== null) {
                $locked->title = $title;
            }
            $locked->save();

            return $locked;
        });
    }

    public function publish(SitePage $page, ?int $expectedVersion = null): SitePage
    {
        return DB::transaction(function () use ($page, $expectedVersion) {
            $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $locked->draft_version !== $expectedVersion) {
                throw new SitePageVersionConflict($locked->draft_version);
            }

            $draft = $this->sanitizePayload($locked->draft_data ?? []);
            $this->validatePayload($draft, $locked->slug);
            $this->validatePublishedContrast($draft, $locked->slug);

            $previousVersion = $locked->published_version;
            $publishedAt = now();
            $locked->published_title = $locked->title;
            $locked->published_data = $draft;
            $locked->published_version = $locked->draft_version;
            $locked->published_at = $publishedAt;
            $locked->save();

            SitePageVersion::query()->updateOrCreate(
                [
                    'site_page_id' => $locked->id,
                    'version' => $locked->published_version,
                ],
                [
                    'title' => $locked->published_title,
                    'data' => $draft,
                    'published_at' => $publishedAt,
                ],
            );

            if ($previousVersion !== null) {
                Cache::forget($this->publicCacheKey($locked->slug, $previousVersion));
            }

            return $locked;
        });
    }

    public function publishedPage(string $slug): ?array
    {
        $page = SitePage::query()->where('slug', $slug)->first();

        if (! $page) {
            return null;
        }

        return $this->publishedPayload($page);
    }

    /**
     * Resolve the published layout for a storefront product page:
     * product-specific > category > shop > null (storefront hardcoded fallback).
     * A layout whose published snapshot has no blocks counts as empty and falls
     * through to the next level.
     */
    public function publishedProductLayout(string $identifier): ?array
    {
        $product = Product::query()
            ->where('is_active', true)
            ->where(function ($query) use ($identifier) {
                if (is_numeric($identifier)) {
                    $query->where('id', (int) $identifier);
                } else {
                    $query->where('slug', $identifier);
                }
            })
            ->first();

        if ($product === null) {
            return null;
        }

        $candidates = [self::PRODUCT_LAYOUT_PRODUCT_PREFIX.$product->id];

        if ($product->category_id !== null) {
            $candidates[] = self::PRODUCT_LAYOUT_CATEGORY_PREFIX.$product->category_id;
        }

        $candidates[] = self::SHOP_PRODUCT_LAYOUT_SLUG;

        foreach ($candidates as $slug) {
            $page = SitePage::query()
                ->where('slug', $slug)
                ->where('page_type', 'product')
                ->first();

            if (
                $page === null
                || ! is_array($page->published_data)
                || ! $this->hasBlocks($page->published_data)
            ) {
                continue;
            }

            return $this->publishedPayload($page);
        }

        return null;
    }

    private function publishedPayload(SitePage $page): ?array
    {
        if (! is_array($page->published_data)) {
            return null;
        }

        $version = $page->published_version ?? 0;
        $cached = Cache::remember(
            $this->publicCacheKey($page->slug, $version),
            now()->addMinutes(10),
            fn () => $this->hydrateMediaArray($page->published_data),
        );

        return [
            'slug' => $page->slug,
            'title' => $page->published_title ?? $page->title,
            'published_data' => $this->normalizeWireShape(is_array($cached) ? $cached : []),
        ];
    }

    private function hasBlocks(array $data): bool
    {
        $content = $data['content'] ?? null;

        return is_array($content) && $content !== [];
    }

    /**
     * Single snapshot for storefront appearance. Theme and banners always come
     * from the same published home page so they stay consistent.
     */
    public function publishedStorefrontAppearance(): array
    {
        $page = SitePage::query()->where('slug', 'home')->first();

        if (! $page || ! is_array($page->published_data)) {
            return ['theme' => null, 'banners' => []];
        }

        $root = $page->published_data['root'] ?? null;
        $props = is_array($root) && is_array($root['props'] ?? null) ? ($root['props'] ?? []) : [];
        $theme = $props['theme'] ?? null;
        $banners = $props['storefrontBanners'] ?? null;

        $normalizedBanners = [];

        if (is_array($banners)) {
            $hydrated = $this->hydrateMedia(['banners' => $banners]);

            foreach ($hydrated['banners'] as $banner) {
                if (! is_array($banner) || ! is_string($banner['id'] ?? null) || ! is_string($banner['placement'] ?? null)) {
                    continue;
                }

                $normalizedBanners[] = [
                    'id' => $banner['id'],
                    'placement' => $banner['placement'],
                    'categorySlug' => $banner['categorySlug'] ?? null,
                    'delay' => is_int($banner['delay'] ?? null) ? $banner['delay'] : null,
                    'content' => $banner['content'] ?? null,
                ];
            }
        }

        return [
            'theme' => SitePageTheme::normalize($theme),
            'banners' => $normalizedBanners,
        ];
    }

    public function hydrateMedia(array $payload): array
    {
        return $this->normalizeWireShape($this->hydrateMediaArray($payload));
    }

    private function hydrateMediaArray(array $payload): array
    {
        $ids = [];
        $this->collectMediaIds($payload, $ids);

        if ($ids === []) {
            return $payload;
        }

        $media = Media::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');

        return $this->hydrateValue($payload, $media);
    }

    /**
     * Laravel decodes an empty JSON object into an empty PHP array, which
     * json_encode would then serialize back as an array. Restore the wire
     * shape at the response boundary so the editor's strict Zod schema sees
     * objects for root.props, block props and zones while content, zone lists
     * and GridSection slots stay JSON arrays.
     */
    private function normalizeWireShape(array $payload): array
    {
        if (array_key_exists('zones', $payload) && is_array($payload['zones'])) {
            if ($payload['zones'] === []) {
                $payload['zones'] = new \stdClass;
            } else {
                foreach ($payload['zones'] as $zone => $blocks) {
                    if (is_array($blocks)) {
                        $payload['zones'][$zone] = $this->normalizeBlockList($blocks);
                    }
                }
            }
        }

        if (isset($payload['root']) && is_array($payload['root'])) {
            if ($payload['root'] === []) {
                $payload['root'] = new \stdClass;
            } elseif (
                array_key_exists('props', $payload['root'])
                && is_array($payload['root']['props'])
                && $payload['root']['props'] === []
            ) {
                $payload['root']['props'] = new \stdClass;
            }
        }

        if (isset($payload['content']) && is_array($payload['content'])) {
            $payload['content'] = $this->normalizeBlockList($payload['content']);
        }

        return $payload;
    }

    /**
     * @param  array<int|string, mixed>  $blocks
     * @return array<int|string, mixed>
     */
    private function normalizeBlockList(array $blocks): array
    {
        foreach ($blocks as $index => $block) {
            if (! is_array($block) || ! isset($block['props']) || ! is_array($block['props'])) {
                continue;
            }

            if ($block['props'] === []) {
                $block['props'] = new \stdClass;
            } elseif (($block['type'] ?? null) === 'GridSection') {
                foreach (self::GRID_SLOT_NAMES as $slot) {
                    if (isset($block['props'][$slot]) && is_array($block['props'][$slot])) {
                        $block['props'][$slot] = $this->normalizeBlockList($block['props'][$slot]);
                    }
                }
            }

            $blocks[$index] = $block;
        }

        return $blocks;
    }

    public function validatePayload(array $data, ?string $slug = null): void
    {
        if (! isset($data['content']) || ! is_array($data['content'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có mảng content.']]);
        }

        if (! isset($data['root']) || ! is_array($data['root'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có root.']]);
        }

        if (strlen((string) json_encode($data)) > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang vượt quá giới hạn kích thước.']]);
        }

        if ($this->depth($data) > self::MAX_DEPTH) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang lồng quá sâu.']]);
        }

        $this->validateTheme($data, $slug);
        $this->validateStorefrontBanners($data, $slug);

        // One shared counter so content, zones and nested grid slots cannot
        // each stay under the limit while the page as a whole explodes.
        $count = 0;
        $this->assertBlocks($data['content'], $count);

        if (isset($data['zones'])) {
            if (! is_array($data['zones'])) {
                throw ValidationException::withMessages(['data' => ['Zones phải là một object.']]);
            }

            foreach ($data['zones'] as $blocks) {
                if (! is_array($blocks)) {
                    throw ValidationException::withMessages(['data' => ['Zone không hợp lệ.']]);
                }

                $this->assertBlocks($blocks, $count);
            }
        }

        $ids = [];
        $this->collectMediaIds($data, $ids);

        if ($ids !== []) {
            $media = Media::query()
                ->whereIn('id', array_values(array_unique($ids)))
                ->get(['id', 'mime_type'])
                ->keyBy('id');

            $missing = array_diff(array_unique($ids), $media->keys()->all());

            if ($missing !== []) {
                throw ValidationException::withMessages([
                    'data' => ['Ảnh không tồn tại trong thư viện media: '.implode(', ', $missing)],
                ]);
            }

            $this->assertIconMediaTypes($data, $media);
            $this->assertBannerImageMediaTypes($data, $media);
        }

        $this->validateLinks($data);

        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;
        app(TemplateService::class)->assertPageComponentsAllowed($tenant, $data);
    }

    /**
     * @param  array<int, mixed>  $blocks
     */
    private function assertBlocks(array $blocks, int &$count, bool $insideGridSlot = false): void
    {
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                throw ValidationException::withMessages(['data' => ['Block không hợp lệ.']]);
            }

            if (! in_array($block['type'], self::COMPONENT_TYPES, true)) {
                throw ValidationException::withMessages(['data' => ['Block không được phép: '.$block['type']]]);
            }

            if (! isset($block['props']) || ! is_array($block['props'])) {
                throw ValidationException::withMessages(['data' => ['Block thiếu props hợp lệ.']]);
            }

            if ($count >= self::MAX_BLOCKS) {
                throw ValidationException::withMessages(['data' => ['Trang có quá nhiều block.']]);
            }

            $count++;

            if ($block['type'] === 'CampaignBanner') {
                $this->assertCampaignBanner($block['props'] ?? []);

                continue;
            }

            if ($block['type'] === 'GridSection') {
                if ($insideGridSlot) {
                    throw ValidationException::withMessages([
                        'data' => ['GridSection không được lồng trong GridSection.'],
                    ]);
                }

                $this->assertGridSection($block['props'], $count);

                continue;
            }

            $this->assertLayoutBlock($block['type'], $block['props']);
        }
    }

    private function assertCreatableSlug(string $slug, string $pageType): void
    {
        if ($pageType === 'product') {
            if (preg_match(self::PRODUCT_LAYOUT_SLUG_PATTERN, $slug) !== 1) {
                throw ValidationException::withMessages([
                    'slug' => ['Slug bố cục sản phẩm phải là product-layout, product-layout-category-{id} hoặc product-layout-product-{id}.'],
                ]);
            }

            return;
        }

        if ($pageType === 'collection') {
            if ($slug !== self::COLLECTION_LAYOUT_SLUG) {
                throw ValidationException::withMessages([
                    'slug' => ['Slug bố cục bộ sưu tập phải là collection-layout.'],
                ]);
            }

            return;
        }

        if (in_array($pageType, ['content', 'policy'], true)) {
            if (preg_match(self::GENERIC_SLUG_PATTERN, $slug) !== 1) {
                throw ValidationException::withMessages([
                    'slug' => ['Slug chỉ gồm chữ thường, số và dấu gạch nối.'],
                ]);
            }

            if ($this->isReservedLayoutSlug($slug)) {
                throw ValidationException::withMessages([
                    'slug' => ['Slug này dành riêng cho bố cục sản phẩm hoặc bộ sưu tập.'],
                ]);
            }

            return;
        }

        throw ValidationException::withMessages([
            'page_type' => ['Loại trang không được phép tạo.'],
        ]);
    }

    private function isReservedLayoutSlug(string $slug): bool
    {
        return $slug === self::COLLECTION_LAYOUT_SLUG
            || str_starts_with($slug, 'product-layout');
    }

    private function assertCampaignBanner(array $props): void
    {
        $slides = $props['slides'] ?? null;

        if (! is_array($slides)) {
            return;
        }

        $count = count($slides);

        if ($count === 0 || $count > 5) {
            throw ValidationException::withMessages([
                'data' => ['CampaignBanner cần từ 1 đến 5 slide.'],
            ]);
        }
    }

    private function assertGridSection(array $props, int &$count): void
    {
        if (array_key_exists('preset', $props) && $props['preset'] !== null) {
            if (! is_string($props['preset']) || ! in_array($props['preset'], self::GRID_PRESETS, true)) {
                throw ValidationException::withMessages(['data' => ['GridSection có preset không hợp lệ.']]);
            }
        }

        if (isset($props['spans'])) {
            if (! is_array($props['spans'])) {
                throw ValidationException::withMessages(['data' => ['GridSection spans phải là object.']]);
            }

            foreach ($props['spans'] as $slot => $span) {
                if (! in_array($slot, self::GRID_SLOT_NAMES, true) || ! is_array($span)) {
                    throw ValidationException::withMessages(['data' => ['GridSection spans không hợp lệ.']]);
                }

                foreach ($span as $breakpoint => $value) {
                    if (! in_array($breakpoint, self::GRID_BREAKPOINTS, true)) {
                        throw ValidationException::withMessages(['data' => ['GridSection spans không hợp lệ.']]);
                    }

                    if (! is_int($value) || $value < 1 || $value > 12) {
                        throw ValidationException::withMessages([
                            'data' => ['Độ rộng cột phải là số nguyên từ 1 đến 12.'],
                        ]);
                    }
                }
            }
        }

        foreach (self::GRID_SLOT_NAMES as $slot) {
            if (! array_key_exists($slot, $props)) {
                continue;
            }

            $children = $props[$slot];

            if (! is_array($children) || ! array_is_list($children)) {
                throw ValidationException::withMessages([
                    'data' => ['Cột của GridSection phải là mảng block.'],
                ]);
            }

            $this->assertBlocks($children, $count, true);
        }
    }

    /**
     * Typed, bounded validation for the functional / page-layout blocks.
     * Known fields are validated only when present, so older payloads and
     * editor-only metadata keep working; unknown extra props stay bounded by
     * the global payload/depth/block limits and the media/link checks.
     */
    private function assertLayoutBlock(string $type, array $props): void
    {
        $headingStyle = ['sans', 'serif'];

        switch ($type) {
            case 'ProductGallery':
                $this->assertPropEnum($props, 'layout', ['main', 'grid', 'featured', 'carousel', 'stacked'], $type);
                $this->assertPropEnum($props, 'ratio', ['square', 'portrait', 'landscape'], $type);
                $this->assertPropBool($props, 'showThumbnails', $type);

                return;

            case 'ProductHeading':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropBool($props, 'showBrand', $type);
                $this->assertPropBool($props, 'showCategory', $type);
                $this->assertPropEnum($props, 'align', ['left', 'center'], $type);

                return;

            case 'ProductPrice':
                $this->assertPropBool($props, 'showCompareAtPrice', $type);
                $this->assertPropBool($props, 'showStock', $type);

                return;

            case 'ProductVariants':
                $this->assertPropString($props, 'label', 120, $type);
                $this->assertPropBool($props, 'showSku', $type);

                return;

            case 'ProductPurchase':
                $this->assertPropString($props, 'addLabel', 80, $type);
                $this->assertPropString($props, 'buyLabel', 80, $type);
                $this->assertPropBool($props, 'showQuantity', $type);
                $this->assertPropBool($props, 'showBuyNow', $type);
                $this->assertPropBool($props, 'showAssurance', $type);

                return;

            case 'ProductDescription':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'emptyText', 500, $type);

                return;

            case 'ProductSpecs':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropEnum($props, 'mode', ['grouped', 'tabs', 'accordion', 'highlights'], $type);

                foreach ($this->assertPropObjectList($props, 'rows', 200, $type) as $index => $row) {
                    $prefix = "rows[{$index}]";
                    $this->assertPropString($row, 'key', 120, $type, $prefix);
                    $this->assertPropString($row, 'label', 180, $type, $prefix);
                    $this->assertPropString($row, 'group', 120, $type, $prefix);
                    $this->assertPropBool($row, 'hidden', $type, $prefix);
                }

                return;

            case 'ProductReviews':
                $this->assertPropString($props, 'title', 180, $type);

                return;

            case 'ProductRelated':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropEnum($props, 'source', ['category', 'latest', 'related', 'same_category'], $type);
                $this->assertPropInt($props, 'limit', 1, 24, $type);

                return;

            case 'CollectionListing':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropEnum($props, 'sort', ['latest', 'price_asc', 'price_desc'], $type);
                $this->assertPropBool($props, 'showSidebar', $type);
                $this->assertPropBool($props, 'showSort', $type);
                $this->assertPropInt($props, 'perPage', 1, 24, $type);

                return;

            case 'StorySection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropString($props, 'quote', 2000, $type);
                $this->assertPropString($props, 'signature', 120, $type);
                $this->assertPropString($props, 'buttonLabel', 80, $type);
                $this->assertPropString($props, 'buttonHref', 500, $type);
                $this->assertPropEnum($props, 'imagePosition', ['left', 'right'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);
                $this->assertPropMediaRef($props, 'image', $type);

                return;

            case 'TeamSection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropEnum($props, 'columns', ['2', '3', '4'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'members', 40, $type) as $index => $member) {
                    $prefix = "members[{$index}]";
                    $this->assertPropString($member, 'name', 120, $type, $prefix);
                    $this->assertPropString($member, 'role', 120, $type, $prefix);
                    $this->assertPropString($member, 'bio', 2000, $type, $prefix);
                    $this->assertPropString($member, 'href', 500, $type, $prefix);
                    $this->assertPropMediaRef($member, 'photo', $type, $prefix);
                }

                return;

            case 'ContactSection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropString($props, 'hours', 500, $type);
                $this->assertPropString($props, 'note', 1000, $type);
                $this->assertPropString($props, 'buttonLabel', 80, $type);
                $this->assertPropString($props, 'buttonHref', 500, $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'channels', 20, $type) as $index => $channel) {
                    $prefix = "channels[{$index}]";
                    $this->assertPropString($channel, 'icon', 60, $type, $prefix);
                    $this->assertPropString($channel, 'label', 120, $type, $prefix);
                    $this->assertPropString($channel, 'value', 500, $type, $prefix);
                    $this->assertPropString($channel, 'href', 500, $type, $prefix);
                    $this->assertPropString($channel, 'note', 500, $type, $prefix);
                }

                return;

            case 'PolicySection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'intro', 2000, $type);
                $this->assertPropString($props, 'updatedLabel', 180, $type);
                $this->assertPropBool($props, 'showToc', $type);
                $this->assertPropString($props, 'contactNote', 1000, $type);
                $this->assertPropString($props, 'contactLabel', 80, $type);
                $this->assertPropString($props, 'contactHref', 500, $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'sections', 50, $type) as $index => $section) {
                    $prefix = "sections[{$index}]";
                    $this->assertPropString($section, 'heading', 180, $type, $prefix);
                    $this->assertPropString($section, 'body', 20000, $type, $prefix);
                }

                return;

            case 'TimelineSection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropEnum($props, 'layout', ['vertical', 'alternating'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'items', 50, $type) as $index => $item) {
                    $prefix = "items[{$index}]";
                    $this->assertPropString($item, 'period', 120, $type, $prefix);
                    $this->assertPropString($item, 'title', 180, $type, $prefix);
                    $this->assertPropString($item, 'description', 2000, $type, $prefix);
                    $this->assertPropMediaRef($item, 'image', $type, $prefix);
                }

                return;

            case 'StatsSection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropEnum($props, 'variant', ['cards', 'inline', 'tinted'], $type);
                $this->assertPropEnum($props, 'columns', ['2', '3', '4'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'items', 24, $type) as $index => $item) {
                    $prefix = "items[{$index}]";
                    $this->assertPropString($item, 'icon', 60, $type, $prefix);
                    $this->assertPropString($item, 'value', 120, $type, $prefix);
                    $this->assertPropString($item, 'label', 180, $type, $prefix);
                    $this->assertPropString($item, 'note', 500, $type, $prefix);
                }

                return;

            case 'TestimonialsSection':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 5000, $type);
                $this->assertPropEnum($props, 'layout', ['grid', 'featured'], $type);
                $this->assertPropEnum($props, 'columns', ['1', '2', '3'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'items', 30, $type) as $index => $item) {
                    $prefix = "items[{$index}]";
                    $this->assertPropString($item, 'quote', 2000, $type, $prefix);
                    $this->assertPropString($item, 'author', 120, $type, $prefix);
                    $this->assertPropString($item, 'role', 120, $type, $prefix);
                    $this->assertPropMediaRef($item, 'avatar', $type, $prefix);
                }

                return;

            case 'FaqCategories':
                $this->assertPropString($props, 'title', 180, $type);
                $this->assertPropString($props, 'description', 2000, $type);
                $this->assertPropBool($props, 'openFirst', $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);

                foreach ($this->assertPropObjectList($props, 'categories', 30, $type) as $index => $category) {
                    $prefix = "categories[{$index}]";
                    $this->assertPropString($category, 'name', 180, $type, $prefix);

                    foreach ($this->assertPropObjectList($category, 'items', 50, $type, $prefix) as $itemIndex => $item) {
                        $itemPrefix = "{$prefix}.items[{$itemIndex}]";
                        $this->assertPropString($item, 'question', 500, $type, $itemPrefix);
                        $this->assertPropString($item, 'answer', 10000, $type, $itemPrefix);
                    }
                }

                return;
        }
    }

    private function propPath(string $prefix, string $key): string
    {
        return $prefix === '' ? $key : $prefix.'.'.$key;
    }

    private function failProp(string $type, string $path, string $message): never
    {
        throw ValidationException::withMessages(['data' => ["{$type}: {$path} {$message}"]]);
    }

    private function assertPropString(array $props, string $key, int $maxLength, string $type, string $prefix = ''): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        $value = $props[$key];

        if (! is_string($value) || mb_strlen($value) > $maxLength) {
            $this->failProp($type, $this->propPath($prefix, $key), "phải là chuỗi tối đa {$maxLength} ký tự.");
        }
    }

    private function assertPropBool(array $props, string $key, string $type, string $prefix = ''): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        if (! is_bool($props[$key])) {
            $this->failProp($type, $this->propPath($prefix, $key), 'phải là boolean.');
        }
    }

    private function assertPropInt(array $props, string $key, int $min, int $max, string $type, string $prefix = ''): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        $value = $props[$key];

        if (! is_int($value) || $value < $min || $value > $max) {
            $this->failProp($type, $this->propPath($prefix, $key), "phải là số nguyên từ {$min} đến {$max}.");
        }
    }

    private function assertPropEnum(array $props, string $key, array $allowed, string $type, string $prefix = ''): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        $value = $props[$key];

        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->failProp(
                $type,
                $this->propPath($prefix, $key),
                'phải là một trong: '.implode(', ', $allowed).'.',
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function assertPropObjectList(array $props, string $key, int $maxItems, string $type, string $prefix = ''): array
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return [];
        }

        $value = $props[$key];
        $path = $this->propPath($prefix, $key);

        if (! is_array($value) || ! array_is_list($value)) {
            $this->failProp($type, $path, 'phải là mảng object.');
        }

        if (count($value) > $maxItems) {
            $this->failProp($type, $path, "có tối đa {$maxItems} phần tử.");
        }

        foreach ($value as $index => $item) {
            if (! is_array($item) || ($item !== [] && array_is_list($item))) {
                $this->failProp($type, "{$path}[{$index}]", 'phải là object.');
            }
        }

        return $value;
    }

    private function assertPropMediaRef(array $props, string $key, string $type, string $prefix = ''): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        $value = $props[$key];
        $path = $this->propPath($prefix, $key);

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->failProp($type, $path, 'phải là object media hoặc null.');
        }

        if (
            array_key_exists('alt', $value)
            && $value['alt'] !== null
            && (! is_string($value['alt']) || mb_strlen($value['alt']) > 255)
        ) {
            $this->failProp($type, "{$path}.alt", 'phải là chuỗi tối đa 255 ký tự.');
        }
    }

    private function validateStorefrontBanners(array $data, ?string $slug): void
    {
        $root = $data['root'] ?? null;
        $props = is_array($root) && is_array($root['props'] ?? null) ? ($root['props'] ?? []) : [];

        if (! array_key_exists('storefrontBanners', $props)) {
            return;
        }

        if ($slug !== 'home') {
            throw ValidationException::withMessages([
                'data.root.props.storefrontBanners' => ['Chỉ trang chủ được thiết lập banner cửa hàng.'],
            ]);
        }

        $banners = $props['storefrontBanners'];

        if (! is_array($banners)) {
            throw ValidationException::withMessages([
                'data.root.props.storefrontBanners' => ['storefrontBanners phải là một mảng.'],
            ]);
        }

        if (count($banners) > 20) {
            throw ValidationException::withMessages([
                'data.root.props.storefrontBanners' => ['Tối đa 20 banner cửa hàng.'],
            ]);
        }

        $allowedPlacements = ['above-header', 'below-header', 'category', 'footer', 'sticky', 'popup'];
        $ids = [];
        $existingCategorySlugs = $this->tenantCategorySlugs();

        foreach ($banners as $index => $banner) {
            if (! is_array($banner)) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} không hợp lệ."],
                ]);
            }

            if (! is_string($banner['id'] ?? null) || trim((string) $banner['id']) === '') {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} thiếu id."],
                ]);
            }

            if (in_array($banner['id'], $ids, true)) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner id '{$banner['id']}' bị trùng."],
                ]);
            }

            $ids[] = $banner['id'];

            if (! is_string($banner['placement'] ?? null) || ! in_array($banner['placement'], $allowedPlacements, true)) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} có placement không hợp lệ."],
                ]);
            }

            if (array_key_exists('categorySlug', $banner) && ! is_string($banner['categorySlug']) && $banner['categorySlug'] !== null) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} categorySlug phải là chuỗi hoặc null."],
                ]);
            }

            if (is_string($banner['categorySlug'] ?? null) && $banner['categorySlug'] !== '' && ! in_array($banner['categorySlug'], $existingCategorySlugs, true)) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} danh mục không tồn tại."],
                ]);
            }

            $delay = $banner['delay'] ?? null;
            if ($delay !== null && (! is_int($delay) || $delay < 0 || $delay > 60)) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} delay phải từ 0 đến 60 giây."],
                ]);
            }

            if (array_key_exists('content', $banner) && ! is_array($banner['content'])) {
                throw ValidationException::withMessages([
                    'data.root.props.storefrontBanners' => ["Banner thứ {$index} content phải là object."],
                ]);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function tenantCategorySlugs(): array
    {
        try {
            return Category::query()->pluck('slug')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function validateTheme(array $data, ?string $slug): void
    {
        $root = $data['root'] ?? null;
        $theme = is_array($root) && is_array($root['props'] ?? null) ? ($root['props']['theme'] ?? null) : null;

        if ($theme === null) {
            return;
        }

        if ($slug !== 'home') {
            throw ValidationException::withMessages([
                'data.root.props.theme' => ['Chỉ trang chủ được đặt bảng màu cửa hàng.'],
            ]);
        }

        SitePageTheme::assertValid($theme);
    }

    /**
     * Publish-only gate: a palette may be saved mid-edit, but it cannot go live
     * with text that fails WCAG AA 4.5:1 against the storefront background or
     * surface. Pages without a theme are never affected.
     */
    private function validatePublishedContrast(array $data, ?string $slug): void
    {
        if ($slug !== 'home') {
            return;
        }

        $root = $data['root'] ?? null;
        $theme = is_array($root) && is_array($root['props'] ?? null) ? ($root['props']['theme'] ?? null) : null;

        $failures = SitePageTheme::contrastFailures($theme);

        if ($failures === []) {
            return;
        }

        $details = implode('; ', array_map(
            static fn (array $failure): string => sprintf(
                '%s (%s trên %s): %.2f:1',
                $failure['label'],
                $failure['pair'][0],
                $failure['pair'][1],
                $failure['ratio'],
            ),
            $failures,
        ));

        throw ValidationException::withMessages([
            'data.root.props.theme' => [
                'Bảng màu chưa đủ tương phản để xuất bản, cần tối thiểu 4.5:1. '.$details,
            ],
        ]);
    }

    private function assertBannerImageMediaTypes(mixed $value, Collection $media): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (in_array($key, ['desktopImage', 'mobileImage'], true) && is_array($item) && is_int($item['mediaId'] ?? null)) {
                $mime = strtolower((string) $media->get($item['mediaId'])?->mime_type);

                if (! in_array($mime, self::ICON_MIME_TYPES, true)) {
                    throw ValidationException::withMessages([
                        'data' => ['Ảnh banner phải là PNG, JPEG hoặc WebP.'],
                    ]);
                }
            }

            $this->assertBannerImageMediaTypes($item, $media);
        }
    }

    private function assertIconMediaTypes(mixed $value, Collection $media): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === 'iconImage' && is_array($item) && is_int($item['mediaId'] ?? null)) {
                $mime = strtolower((string) $media->get($item['mediaId'])?->mime_type);

                if (! in_array($mime, self::ICON_MIME_TYPES, true)) {
                    throw ValidationException::withMessages([
                        'data' => ['Ảnh icon phải là PNG, JPEG hoặc WebP.'],
                    ]);
                }
            }

            $this->assertIconMediaTypes($item, $media);
        }
    }

    private function sanitizePayload(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            // Server resolves media URLs from the tenant media table.
            if (in_array($key, ['media', 'url', 'src'], true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitizePayload($value) : $value;
        }

        return $clean;
    }

    private function collectMediaIds(mixed $value, array &$ids): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === 'mediaId') {
                if (! is_int($item) || $item <= 0) {
                    throw ValidationException::withMessages(['data' => ['mediaId phải là số nguyên dương.']]);
                }

                $ids[] = $item;

                continue;
            }

            $this->collectMediaIds($item, $ids);
        }
    }

    private function hydrateValue(mixed $value, Collection $media): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $hydrated = [];

        foreach ($value as $key => $item) {
            if ($key === 'mediaId' && is_int($item)) {
                $hydrated[$key] = $item;
                $record = $media->get($item);

                if ($record) {
                    $hydrated['media'] = [
                        'url' => $record->url,
                        'alt_text' => $record->alt_text,
                        'mime_type' => $record->mime_type,
                    ];
                }

                continue;
            }

            $hydrated[$key] = $this->hydrateValue($item, $media);
        }

        return $hydrated;
    }

    private function validateLinks(mixed $value): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && str_ends_with(strtolower($key), 'href')) {
                if ($item !== null && ! is_string($item)) {
                    throw ValidationException::withMessages([
                        'data' => ['Liên kết phải là chuỗi đường dẫn.'],
                    ]);
                }

                if (is_string($item) && $item !== '' && ! preg_match('~^(/|https?://)~i', $item)) {
                    throw ValidationException::withMessages([
                        'data' => ['Liên kết chỉ được là đường dẫn nội bộ hoặc http/https.'],
                    ]);
                }
            }

            $this->validateLinks($item);
        }
    }

    private function depth(mixed $value): int
    {
        if (! is_array($value)) {
            return 1;
        }

        $max = 0;

        foreach ($value as $item) {
            $max = max($max, $this->depth($item));
        }

        return $max + 1;
    }

    private function publicCacheKey(string $slug, int $version): string
    {
        return 'tenant_'.(tenant('id') ?? 'central').'_site_page_'.$slug.'_v'.$version.'_payload2';
    }
}
