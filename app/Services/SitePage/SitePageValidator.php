<?php

namespace App\Services\SitePage;

use App\Models\Category;
use App\Models\Media;
use App\Models\Tenant;
use App\Services\Platform\TemplateService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SitePageValidator
{
    public function validate(array $data, ?string $slug = null): void
    {
        if (! isset($data['content']) || ! is_array($data['content'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có mảng content.']]);
        }

        if (! isset($data['root']) || ! is_array($data['root'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có root.']]);
        }

        if (strlen((string) json_encode($data)) > SitePageService::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang vượt quá giới hạn kích thước.']]);
        }

        if ($this->depth($data) > SitePageService::MAX_DEPTH) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang lồng quá sâu.']]);
        }

        $this->validateTheme($data, $slug);
        $this->validateStorefrontBanners($data, $slug);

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

        $ids = SitePageMedia::collectIds($data);

        if ($ids !== []) {
            $media = $this->mediaForValidation(array_values(array_unique($ids)));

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

    public function validatePublishedContrast(array $data, ?string $slug): void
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

    /**
     * @param  array<int, mixed>  $blocks
     */
    private function assertBlocks(array $blocks, int &$count, bool $insideGridSlot = false): void
    {
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                throw ValidationException::withMessages(['data' => ['Block không hợp lệ.']]);
            }

            if (! in_array($block['type'], SitePageService::COMPONENT_TYPES, true)) {
                throw ValidationException::withMessages(['data' => ['Block không được phép: '.$block['type']]]);
            }

            if (! isset($block['props']) || ! is_array($block['props'])) {
                throw ValidationException::withMessages(['data' => ['Block thiếu props hợp lệ.']]);
            }

            if ($count >= SitePageService::MAX_BLOCKS) {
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
            if (! is_string($props['preset']) || ! in_array($props['preset'], SitePageService::GRID_PRESETS, true)) {
                throw ValidationException::withMessages(['data' => ['GridSection có preset không hợp lệ.']]);
            }
        }

        if (isset($props['spans'])) {
            if (! is_array($props['spans'])) {
                throw ValidationException::withMessages(['data' => ['GridSection spans phải là object.']]);
            }

            foreach ($props['spans'] as $slot => $span) {
                if (! in_array($slot, SitePageService::GRID_SLOT_NAMES, true) || ! is_array($span)) {
                    throw ValidationException::withMessages(['data' => ['GridSection spans không hợp lệ.']]);
                }

                foreach ($span as $breakpoint => $value) {
                    if (! in_array($breakpoint, SitePageService::GRID_BREAKPOINTS, true)) {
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

        foreach (SitePageService::GRID_SLOT_NAMES as $slot) {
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

    private function assertLayoutBlock(string $type, array $props): void
    {
        $headingStyle = ['sans', 'serif'];

        switch ($type) {
            case 'SplitHeroSection':
                $this->assertSectionHeading($props, $type);
                $this->assertPropString($props, 'buttonLabel', 80, $type);
                $this->assertPropString($props, 'buttonHref', 500, $type);
                $this->assertPropValue($props, 'buttonHref', $type, '', static function (mixed $value): ?string {
                    if (! is_string($value) || $value === '') {
                        return null;
                    }

                    $href = trim($value);

                    if (
                        $href === ''
                        || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                        || preg_match('~^(/(?!/)|https?://)~i', $href) !== 1
                    ) {
                        return 'Liên kết chỉ được là đường dẫn nội bộ hoặc http/https.';
                    }

                    return null;
                });
                $this->assertPropMediaRef($props, 'image', $type);
                $this->assertPropEnum($props, 'imagePosition', ['left', 'right'], $type);
                $this->assertPropEnum($props, 'imageRatio', ['portrait', 'square', 'landscape'], $type);
                $this->assertPropValue($props, 'objectPosition', $type, '', static function (mixed $value): ?string {
                    if (! is_string($value) || mb_strlen($value) > 120 || preg_match('/^[A-Za-z0-9%.,\s-]+$/', $value) !== 1) {
                        return 'phải là chuỗi object-position hợp lệ tối đa 120 ký tự.';
                    }

                    return null;
                });

                return;

            case 'CategoryShowcase':
                $this->assertPropString($props, 'eyebrow', 120, $type);
                $this->assertPropString($props, 'title', 180, $type);

                if (array_key_exists('items', $props) && $props['items'] !== null) {
                    $items = $props['items'];

                    if (! is_array($items) || ! array_is_list($items)) {
                        $this->failProp($type, 'items', 'phải là mảng object.');
                    }

                    foreach ($items as $index => $item) {
                        $prefix = "items[{$index}]";

                        if (! is_array($item) || ($item !== [] && array_is_list($item))) {
                            $this->failProp($type, $prefix, 'phải là object.');
                        }

                        $this->assertPropString($item, 'title', 180, $type, $prefix);
                        $this->assertPropString($item, 'href', 500, $type, $prefix);
                        $this->assertPropValue($item, 'href', $type, $prefix, static function (mixed $value): ?string {
                            if (! is_string($value) || $value === '') {
                                return null;
                            }

                            $href = trim($value);

                            if (
                                $href === ''
                                || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                                || preg_match('~^(/(?!/)|https?://)~i', $href) !== 1
                            ) {
                                return 'Liên kết chỉ được là đường dẫn nội bộ hoặc http/https.';
                            }

                            return null;
                        });
                        $this->assertPropMediaRef($item, 'image', $type, $prefix);
                    }
                }

                return;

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
                $this->assertPropEnum($props, 'source', ['category', 'latest', 'related', 'same_category', 'semantic'], $type);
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
                $this->assertSectionHeading($props, $type);
                $this->assertPropString($props, 'quote', 2000, $type);
                $this->assertPropString($props, 'signature', 120, $type);
                $this->assertPropString($props, 'buttonLabel', 80, $type);
                $this->assertPropString($props, 'buttonHref', 500, $type);
                $this->assertPropEnum($props, 'imagePosition', ['left', 'right'], $type);
                $this->assertPropEnum($props, 'headingStyle', $headingStyle, $type);
                $this->assertPropMediaRef($props, 'image', $type);

                return;

            case 'TeamSection':
                $this->assertSectionHeading($props, $type);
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
                $this->assertSectionHeading($props, $type);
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
                $this->assertSectionHeading($props, $type);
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
                $this->assertSectionHeading($props, $type);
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
                $this->assertSectionHeading($props, $type);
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
        $this->assertPropValue($props, $key, $type, $prefix, static function (mixed $value) use ($maxLength): ?string {
            if (! is_string($value) || mb_strlen($value) > $maxLength) {
                return "phải là chuỗi tối đa {$maxLength} ký tự.";
            }

            return null;
        });
    }

    private function assertPropBool(array $props, string $key, string $type, string $prefix = ''): void
    {
        $this->assertPropValue($props, $key, $type, $prefix, static function (mixed $value): ?string {
            return is_bool($value) ? null : 'phải là boolean.';
        });
    }

    private function assertPropInt(array $props, string $key, int $min, int $max, string $type, string $prefix = ''): void
    {
        $this->assertPropValue($props, $key, $type, $prefix, static function (mixed $value) use ($min, $max): ?string {
            if (! is_int($value) || $value < $min || $value > $max) {
                return "phải là số nguyên từ {$min} đến {$max}.";
            }

            return null;
        });
    }

    private function assertPropEnum(array $props, string $key, array $allowed, string $type, string $prefix = ''): void
    {
        $this->assertPropValue($props, $key, $type, $prefix, static function (mixed $value) use ($allowed): ?string {
            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                return 'phải là một trong: '.implode(', ', $allowed).'.';
            }

            return null;
        });
    }

    private function assertPropValue(array $props, string $key, string $type, string $prefix, callable $validator): void
    {
        if (! array_key_exists($key, $props) || $props[$key] === null) {
            return;
        }

        $message = $validator($props[$key]);

        if ($message !== null) {
            $this->failProp($type, $this->propPath($prefix, $key), $message);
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

    private function assertBannerImageMediaTypes(mixed $value, Collection $media): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (in_array($key, ['desktopImage', 'mobileImage'], true) && is_array($item) && is_int($item['mediaId'] ?? null)) {
                $mime = strtolower((string) $media->get($item['mediaId'])?->mime_type);

                if (! in_array($mime, SitePageService::ICON_MIME_TYPES, true)) {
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

                if (! in_array($mime, SitePageService::ICON_MIME_TYPES, true)) {
                    throw ValidationException::withMessages([
                        'data' => ['Ảnh icon phải là PNG, JPEG hoặc WebP.'],
                    ]);
                }
            }

            $this->assertIconMediaTypes($item, $media);
        }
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

    /**
     * @param  array<int, int>  $ids
     * @return Collection<int, mixed>
     */
    protected function mediaForValidation(array $ids): Collection
    {
        return Media::query()
            ->whereIn('id', $ids)
            ->get(['id', 'mime_type'])
            ->keyBy('id');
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

    private function assertSectionHeading(array $props, string $type): void
    {
        $this->assertPropString($props, 'eyebrow', 120, $type);
        $this->assertPropString($props, 'title', 180, $type);
        $this->assertPropString($props, 'description', 5000, $type);
    }
}
