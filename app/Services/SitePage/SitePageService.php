<?php

namespace App\Services\SitePage;

use App\Exceptions\SitePageVersionConflict;
use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Models\SitePageVersion;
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
        'SplitHeroSection',
        'CategoryShowcase',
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

    public function __construct(private readonly SitePageValidator $validator) {}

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

    private function lockForDraft(SitePage $page, int $expectedVersion): SitePage
    {
        /** @var SitePage $locked */
        $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

        if ($locked->draft_version !== $expectedVersion) {
            throw new SitePageVersionConflict($locked->draft_version);
        }

        return $locked;
    }

    public function restoreVersion(SitePage $page, int $version, int $expectedVersion): SitePage
    {
        return DB::transaction(function () use ($page, $version, $expectedVersion) {
            $locked = $this->lockForDraft($page, $expectedVersion);

            $this->ensureCurrentPublishedSnapshot($locked);

            $snapshot = SitePageVersion::query()
                ->where('site_page_id', $locked->id)
                ->where('version', $version)
                ->first();

            if ($snapshot === null) {
                throw new NotFoundHttpException('Phiên bản không tồn tại.');
            }

            $snapshotData = $snapshot->getAttribute('data');
            if (! is_array($snapshotData)) {
                throw ValidationException::withMessages([
                    'version' => ['Dữ liệu phiên bản không hợp lệ.'],
                ]);
            }

            $locked->draft_data = $this->sanitizePayload($snapshotData);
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
            $locked = $this->lockForDraft($page, $expectedVersion);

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
            $this->validator->validatePublishedContrast($draft, $locked->slug);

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
            'published_data' => $this->normalizeWireShape($cached),
        ];
    }

    private function hasBlocks(array $data): bool
    {
        $content = $data['content'] ?? null;

        return is_array($content) && $content !== [];
    }

    public function publishedStorefrontAppearance(): array
    {
        $page = SitePage::query()->where('slug', 'home')->first();

        if (! $page || ! is_array($page->published_data)) {
            return ['theme' => null, 'banners' => []];
        }

        $root = $page->published_data['root'] ?? null;
        $props = is_array($root) && is_array($root['props'] ?? null) ? $root['props'] : [];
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
        $ids = SitePageMedia::collectIds($payload);

        if ($ids === []) {
            return $payload;
        }

        $media = Media::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');

        return $this->hydrateValue($payload, $media);
    }

    private function normalizeWireShape(mixed $payload): array
    {
        // Cached values may come from an older publisher. Never serialize a malformed page tree.
        if (! is_array($payload)) {
            return [];
        }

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
        $this->validator->validate($data, $slug);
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

    private function sanitizePayload(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (in_array($key, ['media', 'url', 'src'], true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitizePayload($value) : $value;
        }

        return $clean;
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

    private function publicCacheKey(string $slug, int $version): string
    {
        return 'tenant_'.(tenant('id') ?? 'central').'_site_page_'.$slug.'_v'.$version.'_payload2';
    }
}
