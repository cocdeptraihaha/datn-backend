<?php

namespace App\Services\Fashion;

use App\Models\Media;
use App\Models\SitePage;
use App\Services\SitePage\SitePageService;

class FashionPagePublisher
{
    private const MARKER_KEY = '_fashionPages';

    private const MARKER_VERSION = 1;

    private const EMPTY_DRAFT = [
        'content' => [],
        'root' => ['props' => []],
    ];

    private const SEEDER_DEFAULT_TITLES = [
        'home' => 'Trang chủ',
        'about' => 'Giới thiệu',
        'contact' => 'Liên hệ',
        'shipping-policy' => 'Chính sách giao hàng',
        'return-policy' => 'Chính sách đổi trả',
        'privacy-policy' => 'Chính sách bảo mật',
    ];

    private const GRID_SLOTS = ['column1', 'column2', 'column3', 'column4'];

    private const GRID_PRESET_COUNTS = [
        'one' => 1,
        'halves' => 2,
        'third-left' => 2,
        'third-right' => 2,
        'thirds' => 3,
        'quarters' => 4,
    ];

    private bool $mediaUrlsChanged = false;

    public function __construct(private readonly SitePageService $pages) {}

    /**
     * @param  array<int, string>  $urls
     * @return array<string, array{mediaId: int, alt: string}>
     */
    public function ensureBannerMedia(string $shopSlug, array $urls): array
    {
        $this->mediaUrlsChanged = false;
        $shopLabel = $shopSlug === 'nep-studio' ? 'NẾP Studio' : 'NHỊP Daily';
        $labels = [
            'hero' => $shopLabel.' - ảnh hero bộ sưu tập',
            'promo1' => $shopLabel.' - banner chiến dịch 1',
            'promo2' => $shopLabel.' - banner chiến dịch 2',
            'look1' => $shopLabel.' - phối đồ 1',
            'look2' => $shopLabel.' - phối đồ 2',
            'look3' => $shopLabel.' - phối đồ 3',
        ];

        $media = [];

        foreach (FashionPages::BANNER_KEYS as $index => $key) {
            $url = $urls[$index];
            $alt = $labels[$key];
            $path = 'fashion-demo/'.$shopSlug.'/banners/'.$key.'.webp';

            $record = Media::query()->where('url', $url)->orderBy('id')->first();

            if ($record === null) {
                $record = Media::query()->where('path', $path)->orderBy('id')->first();

                if ($record !== null) {
                    if ($record->url !== $url) {
                        $this->mediaUrlsChanged = true;
                    }

                    $record->forceFill([
                        'url' => $url,
                        'mime_type' => 'image/webp',
                        'alt_text' => $alt,
                    ])->save();
                } else {
                    $record = Media::create([
                        'disk' => 'public',
                        'path' => $path,
                        'url' => $url,
                        'mime_type' => 'image/webp',
                        'size_bytes' => 0,
                        'alt_text' => $alt,
                    ]);
                }
            }

            $media[$key] = [
                'mediaId' => (int) $record->id,
                'alt' => $alt,
            ];
        }

        return $media;
    }

    /**
     * @param  array<int, array{slug: string, title: string, page_type: string, data: array<string, mixed>}>  $definitions
     */
    public function publishDefinitions(array $definitions): void
    {
        foreach ($definitions as $definition) {
            $slug = $definition['slug'];
            $title = $definition['title'];
            $pageType = $definition['page_type'];
            $desired = $this->withMarker($definition['data'], $title);

            $page = SitePage::query()->where('slug', $slug)->first();

            if ($page !== null) {
                if (! $this->canReplace($page)) {
                    continue;
                }

                if ($this->isUpToDate($page, $title, $desired)) {
                    if ($this->mediaUrlsChanged) {
                        $this->pages->publish($page, (int) $page->draft_version);
                    }

                    continue;
                }
            }

            if ($page === null) {
                $page = $slug === 'home'
                    ? SitePage::create([
                        'slug' => 'home',
                        'title' => $title,
                        'page_type' => 'home',
                        'draft_data' => self::EMPTY_DRAFT,
                        'draft_version' => 1,
                    ])
                    : $this->pages->createPage($slug, $title, $pageType);
            }

            $draft = $this->pages->saveDraft($page, $desired, (int) $page->draft_version, $title);
            $this->pages->publish($draft, (int) $draft->draft_version);
        }
    }

    private function canReplace(SitePage $page): bool
    {
        $draftHasMarker = $this->hasMarker($page->draft_data);
        $publishedHasMarker = $this->hasMarker($page->published_data);

        if (! $draftHasMarker && ! $publishedHasMarker) {
            return $this->isUntouchedSeederDefault($page);
        }

        if ($this->markerState($page->draft_data, $page->title) !== 'valid') {
            return false;
        }

        if ($page->published_version === null) {
            return $page->published_data === null;
        }

        return $this->markerState($page->published_data, $page->published_title ?? $page->title) === 'valid';
    }

    private function isUntouchedSeederDefault(SitePage $page): bool
    {
        if ((int) $page->draft_version !== 1 || (int) $page->published_version !== 1) {
            return false;
        }

        if ($page->published_data === null || $page->draft_data !== $page->published_data) {
            return false;
        }

        if (($page->published_title ?? $page->title) !== $page->title) {
            return false;
        }

        return (self::SEEDER_DEFAULT_TITLES[$page->slug] ?? null) === $page->title;
    }

    private function isUpToDate(SitePage $page, string $title, array $desired): bool
    {
        if ($page->published_version === null || $page->published_data === null) {
            return false;
        }

        if ($page->title !== $title || ($page->published_title ?? $page->title) !== $title) {
            return false;
        }

        return $page->draft_data == $desired && $page->published_data == $desired;
    }

    private function withMarker(array $data, string $title): array
    {
        $data = $this->stripMarker($data);
        $data['root']['props'][self::MARKER_KEY] = [
            'version' => self::MARKER_VERSION,
            'fingerprint' => $this->fingerprint($data),
            'title' => $title,
        ];

        return $data;
    }

    private function hasMarker(mixed $data): bool
    {
        if (! is_array($data)) {
            return false;
        }

        $props = $data['root']['props'] ?? null;

        return is_array($props) && array_key_exists(self::MARKER_KEY, $props);
    }

    private function markerState(mixed $data, ?string $pageTitle): string
    {
        if (! is_array($data)) {
            return 'modified';
        }

        $props = $data['root']['props'] ?? null;

        if (! is_array($props) || ! array_key_exists(self::MARKER_KEY, $props)) {
            return 'missing';
        }

        $marker = $props[self::MARKER_KEY];

        if (! is_array($marker)) {
            return 'modified';
        }

        $fingerprint = $marker['fingerprint'] ?? null;
        $markerTitle = $marker['title'] ?? null;

        if (! is_string($fingerprint) || ! is_string($markerTitle) || ! is_string($pageTitle)) {
            return 'modified';
        }

        if ($markerTitle !== $pageTitle) {
            return 'modified';
        }

        if (
            hash_equals($fingerprint, $this->fingerprint($data))
            || hash_equals($fingerprint, $this->legacyFingerprint($data))
        ) {
            return 'valid';
        }

        return 'modified';
    }

    private function stripMarker(array $data): array
    {
        if (
            isset($data['root'])
            && is_array($data['root'])
            && isset($data['root']['props'])
            && is_array($data['root']['props'])
        ) {
            unset($data['root']['props'][self::MARKER_KEY]);
        }

        return $data;
    }

    private function fingerprint(array $data): string
    {
        return $this->hashData($this->normalizeShape($this->stripMarker($data)));
    }

    private function legacyFingerprint(array $data): string
    {
        return $this->hashData($this->legacyShape($this->stripMarker($data)));
    }

    private function hashData(array $data): string
    {
        $canonical = $this->canonicalize($data);

        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    private function normalizeShape(array $data): array
    {
        $data = $this->mapBlocks($data, fn (string $type, array $props): array => match ($type) {
            'GridSection' => $this->normalizeGridProps($props),
            'ProductGrid' => $this->normalizeProductGridProps($props),
            default => $props,
        });

        if (! array_key_exists('zones', $data) || $data['zones'] === []) {
            $data['zones'] = [];
        }

        return $data;
    }

    private function legacyShape(array $data): array
    {
        $data = $this->mapBlocks($data, fn (string $type, array $props): array => match ($type) {
            'GridSection' => $this->legacyGridProps($props),
            'ProductGrid' => $this->legacyProductGridProps($props),
            default => $props,
        });

        if (array_key_exists('zones', $data) && $data['zones'] === []) {
            unset($data['zones']);
        }

        return $data;
    }

    private function normalizeGridProps(array $props): array
    {
        foreach (self::GRID_SLOTS as $slot) {
            if (! isset($props[$slot]) || ! is_array($props[$slot])) {
                $props[$slot] = [];
            }
        }

        if (! array_key_exists('activeColumns', $props)) {
            $props['activeColumns'] = $this->activeColumnCount($props);
        }

        return $props;
    }

    private function legacyGridProps(array $props): array
    {
        $expected = $this->activeColumnCount($props);

        if (array_key_exists('activeColumns', $props) && $props['activeColumns'] === $expected) {
            unset($props['activeColumns']);
        }

        foreach (self::GRID_SLOTS as $slot) {
            if (array_key_exists($slot, $props) && $props[$slot] === []) {
                unset($props[$slot]);
            }
        }

        return $props;
    }

    private function normalizeProductGridProps(array $props): array
    {
        if (
            ! array_key_exists('categorySlug', $props)
            || $props['categorySlug'] === null
            || $props['categorySlug'] === ''
        ) {
            $props['categorySlug'] = null;
        }

        return $props;
    }

    private function legacyProductGridProps(array $props): array
    {
        $slug = $props['categorySlug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            $props['categorySlug'] = '';
        }

        return $props;
    }

    private function activeColumnCount(array $props): int
    {
        $preset = is_string($props['preset'] ?? null) ? $props['preset'] : 'one';
        $count = self::GRID_PRESET_COUNTS[$preset] ?? 1;

        foreach (self::GRID_SLOTS as $index => $slot) {
            if (is_array($props[$slot] ?? null) && $props[$slot] !== []) {
                $count = max($count, $index + 1);
            }
        }

        return min(max($count, 1), 4);
    }

    private function mapBlocks(mixed $value, callable $transform): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (
            isset($value['type'], $value['props'])
            && is_string($value['type'])
            && is_array($value['props'])
        ) {
            $value['props'] = $transform($value['type'], $value['props']);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->mapBlocks($item, $transform);
            }
        }

        return $value;
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->canonicalize($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }
}
