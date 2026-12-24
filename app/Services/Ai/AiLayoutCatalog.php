<?php

namespace App\Services\Ai;

use App\Models\Category;
use App\Models\Media;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ReviewImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the bounded, permission-aware storefront context for the layout
 * assistant. Only current-tenant records are read, only images secured by
 * media.view are shared, and no URLs or storage paths are sent to the model.
 */
class AiLayoutCatalog
{
    public const MAX_PRODUCTS = 20;

    public const MAX_CATEGORIES = 20;

    public const MAX_LIBRARY_SCAN = 100;

    /** @var array<int, string> */
    private const IMAGE_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'];

    /** @var array<int, string> */
    private const PRIVATE_PATH_SEGMENTS = [
        'reviews',
        'review',
        'returns',
        'return',
        'refunds',
        'refund',
        'evidence',
        'after-sales',
        'after_sales',
        'support',
        'backup',
        'backups',
        'invoices',
    ];

    public function __construct(
        private readonly AiGuard $guard,
        private readonly AiLayoutThumbnailer $thumbnails,
    ) {}

    /**
     * @param  array<int, mixed>  $permissions
     * @return array{
     *     products: array<int, array<string, mixed>>,
     *     categories: array<int, array<string, mixed>>,
     *     media: array<int, array{id: int, alt_text: string|null, filename: string|null, mime_type: string, width: int|null, height: int|null}>,
     *     category_slugs: array<string, true>,
     *     media_ids: array<int, true>,
     *     response_media: array<int, Media>,
     *     thumbnails: array<int, array{media_id: int, mime_type: string, data: string}>
     * }
     */
    public function build(string $prompt, array $permissions): array
    {
        $permissions = array_values(array_filter($permissions, 'is_string'));
        $tokens = $this->tokens($prompt);
        $canProducts = $this->allows($permissions, 'products.view');
        $canCategories = $this->allows($permissions, 'categories.view');
        $canMedia = $this->allows($permissions, 'media.view');

        $productMedia = [];
        $products = $canProducts ? $this->products($tokens, $canCategories, $canMedia, $productMedia) : [];
        $categoryMedia = [];
        $categories = $canCategories ? $this->categories($tokens, $canMedia, $categoryMedia) : [];

        $categorySlugs = [];

        foreach ($categories as $category) {
            $categorySlugs[$category['slug']] = true;
        }

        $media = [];
        $responseMedia = [];
        $thumbnails = [];

        if ($canMedia) {
            $candidates = $this->mediaCandidates($productMedia, $categoryMedia, $tokens);
            $deadline = microtime(true) + AiLayoutThumbnailer::TIME_BUDGET_SECONDS;
            $totalBytes = 0;
            $partCount = 0;

            foreach ($candidates as $mediaRow) {
                $id = (int) $mediaRow->id;
                $thumb = null;

                if ($partCount < AiLayoutThumbnailer::MAX_PARTS && microtime(true) < $deadline) {
                    $thumb = $this->thumbnails->make($mediaRow, $deadline);

                    if (
                        $thumb !== null
                        && $totalBytes + strlen($thumb['data']) <= AiLayoutThumbnailer::MAX_TOTAL_BYTES
                    ) {
                        $thumbnails[] = [
                            'media_id' => $id,
                            'mime_type' => $thumb['mime_type'],
                            'data' => $thumb['data'],
                        ];
                        $totalBytes += strlen($thumb['data']);
                        $partCount++;
                    } else {
                        $thumb = null;
                    }
                }

                $safeAlt = $this->clean($mediaRow->alt_text, 120);
                $media[] = [
                    'id' => $id,
                    'alt_text' => $safeAlt,
                    'filename' => $this->safeFilename($mediaRow->path),
                    'mime_type' => (string) $mediaRow->mime_type,
                    'width' => $thumb !== null ? $thumb['width'] : null,
                    'height' => $thumb !== null ? $thumb['height'] : null,
                ];
                $responseMedia[$id] = $mediaRow;
            }
        }

        $mediaIds = array_fill_keys(array_map('intval', array_column($media, 'id')), true);
        $products = $this->reconcileProducts($products, $categorySlugs, $mediaIds);
        $categories = $this->reconcileCategories($categories, $categorySlugs, $mediaIds);

        return [
            'products' => $products,
            'categories' => $categories,
            'media' => $media,
            'category_slugs' => $categorySlugs,
            'media_ids' => $mediaIds,
            'response_media' => $responseMedia,
            'thumbnails' => $thumbnails,
        ];
    }

    /**
     * @param  array<int, mixed>  $permissions
     */
    private function allows(array $permissions, string $permission): bool
    {
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<int, array{media: Media, text: string}>  $productMedia
     * @return array<int, array<string, mixed>>
     */
    private function products(array $tokens, bool $canCategories, bool $canMedia, array &$productMedia): array
    {
        $rows = Product::query()
            ->where('is_active', true)
            ->with(['category', 'thumbnail.media', 'images.media'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::MAX_LIBRARY_SCAN)
            ->get();

        $ranked = [];

        foreach ($rows as $index => $product) {
            $name = $this->clean($product->name, 120);

            if ($name === null) {
                continue;
            }

            $category = $canCategories && $product->category instanceof Category
                ? $product->category
                : null;
            $categoryName = $category !== null ? $this->clean($category->name, 120) : null;
            $categorySlug = $category !== null && is_string($category->slug) && $category->slug !== ''
                ? $category->slug
                : null;
            $description = $this->clean($product->description, 400);
            $imageMedia = null;

            if ($canMedia) {
                $imageMedia = $product->thumbnail?->media ?? $product->images->first()?->media;

                if ($imageMedia instanceof Media && $this->isTrustedImage($imageMedia)) {
                    $productMedia[(int) $imageMedia->id] ??= [
                        'media' => $imageMedia,
                        'text' => implode(' ', array_filter([$name, $product->brand, $categoryName, $categorySlug])),
                    ];
                } else {
                    $imageMedia = null;
                }
            }

            $haystack = $this->fold(implode(' ', array_filter([
                $name,
                $product->brand,
                $description,
                $categoryName,
                $categorySlug,
            ])));

            $ranked[] = [
                'score' => $this->score($tokens, $haystack),
                'index' => $index,
                'row' => array_filter([
                    'name' => $name,
                    'price' => round((float) $product->base_price, 2),
                    'description' => $description,
                    'category' => $categoryName !== null && $categorySlug !== null
                        ? ['name' => $categoryName, 'slug' => $categorySlug]
                        : null,
                    'image_media_id' => $imageMedia instanceof Media ? (int) $imageMedia->id : null,
                ], static fn (mixed $value): bool => $value !== null),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['index']] <=> [$a['score'], $b['index']]);

        return array_map(
            static fn (array $row): array => $row['row'],
            array_slice($ranked, 0, self::MAX_PRODUCTS),
        );
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<int, array{media: Media, text: string}>  $categoryMedia
     * @return array<int, array<string, mixed>>
     */
    private function categories(array $tokens, bool $canMedia, array &$categoryMedia): array
    {
        $rows = Category::query()
            ->with(['media', 'parent'])
            ->withCount(['products' => static fn ($query) => $query->where('is_active', true)])
            ->orderBy('id')
            ->limit(self::MAX_LIBRARY_SCAN)
            ->get();

        $ranked = [];

        foreach ($rows as $index => $category) {
            $name = $this->clean($category->name, 120);
            $slug = is_string($category->slug) ? trim($category->slug) : '';

            if ($name === null || $slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
                continue;
            }

            $parent = $category->parent;
            $parentSlug = $parent instanceof Category
                && is_string($parent->slug)
                && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $parent->slug) === 1
                ? $parent->slug
                : null;
            $media = null;

            if ($canMedia && $category->media instanceof Media && $this->isTrustedImage($category->media)) {
                $media = $category->media;
                $categoryMedia[(int) $media->id] ??= [
                    'media' => $media,
                    'text' => implode(' ', array_filter([$name, $slug, $parentSlug])),
                ];
            }

            $ranked[] = [
                'score' => $this->score($tokens, $this->fold($name.' '.$slug.' '.($parentSlug ?? ''))),
                'index' => $index,
                'row' => array_filter([
                    'name' => $name,
                    'slug' => $slug,
                    'parent_slug' => $parentSlug,
                    'product_count' => (int) $category->products_count,
                    'image_media_id' => $media instanceof Media ? (int) $media->id : null,
                ], static fn (mixed $value): bool => $value !== null),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['index']] <=> [$a['score'], $b['index']]);

        return array_map(
            static fn (array $row): array => $row['row'],
            array_slice($ranked, 0, self::MAX_CATEGORIES),
        );
    }

    /**
     * @param  array<int, array{media: Media, text: string}>  $productMedia
     * @param  array<int, array{media: Media, text: string}>  $categoryMedia
     * @param  array<int, string>  $tokens
     * @return array<int, Media>
     */
    private function mediaCandidates(array $productMedia, array $categoryMedia, array $tokens): array
    {
        $pool = [];
        $seen = [];
        $extraText = [];

        foreach ([$productMedia, $categoryMedia] as $group) {
            foreach ($group as $id => $entry) {
                $mediaRow = $entry['media'];

                if (isset($seen[$id]) || ! $this->isTrustedImage($mediaRow)) {
                    continue;
                }

                $seen[$id] = true;
                $pool[] = $mediaRow;
                $extraText[$id] = $entry['text'];
            }
        }

        try {
            $library = Media::query()
                ->whereRaw('LOWER(mime_type) LIKE ?', ['image/%'])
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(self::MAX_LIBRARY_SCAN)
                ->get();
        } catch (Throwable) {
            $library = new Collection;
        }

        foreach ($library as $mediaRow) {
            $id = (int) $mediaRow->id;

            if (isset($seen[$id]) || ! $this->isTrustedImage($mediaRow)) {
                continue;
            }

            $seen[$id] = true;
            $pool[] = $mediaRow;
            $extraText[$id] = '';
        }

        $privateIds = $this->privateMediaIds(array_map(static fn (Media $row): int => (int) $row->id, $pool));

        if ($privateIds === null) {
            return [];
        }

        $scored = [];

        foreach ($pool as $index => $mediaRow) {
            $id = (int) $mediaRow->id;

            if (isset($privateIds[$id])) {
                continue;
            }

            $haystack = $this->fold(
                (string) $mediaRow->alt_text.' '.basename((string) $mediaRow->path).' '.($extraText[$id] ?? ''),
            );
            $scored[] = [
                'score' => $this->score($tokens, $haystack),
                'index' => $index,
                'media' => $mediaRow,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['index']] <=> [$a['score'], $b['index']]);

        return array_map(
            static fn (array $row): Media => $row['media'],
            array_slice($scored, 0, AiLayoutThumbnailer::MAX_PARTS),
        );
    }

    /**
     * @param  array<int, int>  $candidateIds
     * @return array<int, true>|null Null means lookup failed and images must be skipped.
     */
    private function privateMediaIds(array $candidateIds): ?array
    {
        $ids = array_values(array_unique(array_filter($candidateIds, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $private = [];

        try {
            foreach (ReviewImage::query()->whereIn('media_id', $ids)->pluck('media_id') as $id) {
                $private[(int) $id] = true;
            }
        } catch (Throwable) {
            return null;
        }

        $wanted = array_fill_keys($ids, true);

        try {
            $rows = OrderReturn::query()
                ->whereNotNull('image_media_ids')
                ->select(['id', 'image_media_ids'])
                ->lazyById(200, 'id');

            foreach ($rows as $row) {
                $rawIds = $row->image_media_ids;
                $decoded = is_array($rawIds) ? $rawIds : json_decode((string) $rawIds, true);

                if (! is_array($decoded)) {
                    continue;
                }

                foreach ($decoded as $id) {
                    if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                        $id = (int) $id;

                        if (isset($wanted[$id])) {
                            $private[$id] = true;
                        }
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $private;
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<string, true>  $categorySlugs
     * @param  array<int, true>  $mediaIds
     * @return array<int, array<string, mixed>>
     */
    private function reconcileProducts(array $products, array $categorySlugs, array $mediaIds): array
    {
        foreach ($products as $index => $product) {
            if (isset($product['category']['slug']) && ! isset($categorySlugs[$product['category']['slug']])) {
                unset($products[$index]['category']);
            }

            if (isset($product['image_media_id']) && ! isset($mediaIds[$product['image_media_id']])) {
                unset($products[$index]['image_media_id']);
            }
        }

        return array_values($products);
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @param  array<string, true>  $categorySlugs
     * @param  array<int, true>  $mediaIds
     * @return array<int, array<string, mixed>>
     */
    private function reconcileCategories(array $categories, array $categorySlugs, array $mediaIds): array
    {
        foreach ($categories as $index => $category) {
            if (isset($category['image_media_id']) && ! isset($mediaIds[$category['image_media_id']])) {
                unset($categories[$index]['image_media_id']);
            }

            if (isset($category['parent_slug']) && ! isset($categorySlugs[$category['parent_slug']])) {
                unset($categories[$index]['parent_slug']);
            }
        }

        return array_values($categories);
    }

    private function safeFilename(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $name = basename(str_replace('\\', '/', $path));

        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }

        $name = $this->clean($name, 80);

        if ($name === null || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            return null;
        }

        return $name;
    }

    private function isTrustedImage(Media $media): bool
    {
        $mime = strtolower((string) $media->mime_type);

        if (! in_array($mime, self::IMAGE_MIMES, true)) {
            return false;
        }

        if (! is_string($media->disk) || ! in_array($media->disk, ['public', 'r2'], true)) {
            return false;
        }

        $path = strtolower(str_replace('\\', '/', (string) $media->path));

        if (! $this->thumbnails->isSafePath($path)) {
            return false;
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if (in_array($segment, self::PRIVATE_PATH_SEGMENTS, true)) {
                return false;
            }
        }

        if (count($segments) >= 4 && $segments[0] === 'tenants' && $segments[2] === 'media') {
            $tenantId = $this->currentTenantId();

            return $tenantId !== null && $segments[1] === $tenantId;
        }

        if (count($segments) >= 3 && $segments[0] === 'fashion-demo-media') {
            $tenantId = $this->currentTenantId();

            return $tenantId !== null && $segments[1] === $tenantId;
        }

        if (count($segments) >= 2 && in_array($segments[0], ['media', 'fashion-demo'], true)) {
            return true;
        }

        return false;
    }

    private function currentTenantId(): ?string
    {
        try {
            $tenantId = tenant('id');
        } catch (Throwable) {
            return null;
        }

        if (! is_string($tenantId) && ! is_int($tenantId)) {
            return null;
        }

        $tenantId = strtolower(trim((string) $tenantId));

        return $tenantId === '' ? null : $tenantId;
    }

    private function clean(?string $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $clean = trim($this->guard->sanitizeUntrusted($value, $max));

        return $clean === '' ? null : $clean;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $prompt): array
    {
        $folded = $this->fold($prompt);
        $parts = preg_split('/[^a-z0-9]+/', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = [
            'cho', 'cua', 'va', 'cac', 'voi', 'trang', 'moi', 'mot', 'nhung', 'thiet', 'ke',
            'tao', 'them', 'anh', 'san', 'pham', 'danh', 'muc', 'khong', 'hang', 'shop', 'ban',
            'the', 'and', 'for', 'with', 'page', 'store', 'layout',
        ];

        $tokens = [];

        foreach ($parts as $part) {
            if (strlen($part) < 2 || in_array($part, $stop, true)) {
                continue;
            }

            $tokens[$part] = true;

            if (count($tokens) >= 20) {
                break;
            }
        }

        return array_keys($tokens);
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function score(array $tokens, string $haystack): int
    {
        $score = 0;

        foreach ($tokens as $token) {
            if (str_contains($haystack, $token)) {
                $score++;
            }
        }

        return $score;
    }

    private function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::lower(Str::ascii($text))));
    }
}
