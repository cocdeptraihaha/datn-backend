<?php

namespace App\Services\Tenant;

use App\Exceptions\SitePageVersionConflict;
use App\Models\Category;
use App\Models\Media;
use App\Models\SitePage;
use App\Models\Tenant;
use App\Services\Platform\TemplateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    ];

    public const MAX_BLOCKS = 100;

    public const MAX_PAYLOAD_BYTES = 1048576;

    public const MAX_DEPTH = 12;

    public const PAGE_TYPES = ['home', 'content', 'policy'];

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
            $locked->published_title = $locked->title;
            $locked->published_data = $draft;
            $locked->published_version = $locked->draft_version;
            $locked->published_at = now();
            $locked->save();

            if ($previousVersion !== null) {
                Cache::forget($this->publicCacheKey($locked->slug, $previousVersion));
            }

            return $locked;
        });
    }

    public function publishedPage(string $slug): ?array
    {
        $page = SitePage::query()->where('slug', $slug)->first();

        if (! $page || ! is_array($page->published_data)) {
            return null;
        }

        $version = $page->published_version ?? 0;
        $payload = Cache::remember(
            $this->publicCacheKey($page->slug, $version),
            now()->addMinutes(10),
            fn () => $this->hydrateMedia($page->published_data ?? []),
        );

        return [
            'slug' => $page->slug,
            'title' => $page->published_title ?? $page->title,
            'published_data' => $payload,
        ];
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
        $ids = [];
        $this->collectMediaIds($payload, $ids);

        if ($ids === []) {
            return $this->normalizeZones($payload);
        }

        $media = Media::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');

        return $this->normalizeZones($this->hydrateValue($payload, $media));
    }

    /**
     * Laravel decodes an empty JSON object into an empty PHP array, which
     * json_encode would then serialize back as an array. Force the wire shape
     * back to a JSON object so the editor's strict Zod schema stays happy.
     */
    private function normalizeZones(array $payload): array
    {
        if (array_key_exists('zones', $payload) && $payload['zones'] === []) {
            $payload['zones'] = new \stdClass;
        }

        return $payload;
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

            if ($block['type'] !== 'GridSection') {
                continue;
            }

            if ($insideGridSlot) {
                throw ValidationException::withMessages([
                    'data' => ['GridSection không được lồng trong GridSection.'],
                ]);
            }

            $this->assertGridSection($block['props'], $count);
        }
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
            if (is_string($key) && str_ends_with(strtolower($key), 'href') && is_string($item) && $item !== '') {
                if (! preg_match('~^(/|https?://)~i', $item)) {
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
        return 'tenant_'.(tenant('id') ?? 'central').'_site_page_'.$slug.'_v'.$version;
    }
}
