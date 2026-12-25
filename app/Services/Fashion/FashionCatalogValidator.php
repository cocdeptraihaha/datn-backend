<?php

namespace App\Services\Fashion;

use JsonException;
use RuntimeException;

class FashionCatalogValidator
{
    public const SHOP_SLUGS = ['nep-studio', 'nhip-daily'];

    public const SINGLE_SHOP_SLUGS = ['nhip-daily'];

    public const PARENT_CATEGORY_COUNT = 5;

    public const CHILD_CATEGORY_COUNT = 15;

    public const BANNER_COUNT = 6;

    public const BANNER_LABELS = ['hero', 'promo1', 'promo2', 'look1', 'look2', 'look3'];

    /**
     * Validate the catalog object and every referenced image file before any write.
     *
     * @return array<string, mixed>
     */
    public function validate(string $catalogPath): array
    {
        if (! is_file($catalogPath) || ! is_readable($catalogPath)) {
            throw new RuntimeException("Fashion catalog file is missing or unreadable: {$catalogPath}.");
        }

        $raw = file_get_contents($catalogPath);

        if ($raw === false) {
            throw new RuntimeException("Could not read fashion catalog file: {$catalogPath}.");
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Fashion catalog is not valid JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Fashion catalog must be a JSON object.');
        }

        $assetRoot = realpath(dirname($catalogPath));

        if ($assetRoot === false || ! is_dir($assetRoot)) {
            throw new RuntimeException('Fashion catalog directory could not be resolved: '.dirname($catalogPath).'.');
        }

        $files = [];
        $categories = $this->validateCategories($data['categories'] ?? null, $assetRoot, $files);
        $products = $this->validateProducts($data['products'] ?? null, $categories, $assetRoot, $files);
        [$banners, $shops] = $this->validateBanners($data['banners'] ?? null, $assetRoot, $files);
        $storefront = $shops === self::SINGLE_SHOP_SLUGS
            ? $this->validateStorefrontTemplate($assetRoot, $files)
            : null;
        $stats = $this->buildStats($categories, $products, $files);

        return [
            'catalog_file' => realpath($catalogPath) ?: $catalogPath,
            'asset_root' => $assetRoot,
            'shops' => $shops,
            'categories' => array_merge($categories['roots'], $categories['children']),
            'products' => $products,
            'banners' => $banners,
            'storefront' => $storefront,
            'files' => $files,
            'stats' => $stats,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assertRowArray(mixed $row, string $label): array
    {
        if (! is_array($row)) {
            throw new RuntimeException("{$label} must be an object.");
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $seen
     */
    private function validatedRowSlug(array $row, string $label, array $seen, string $kind): string
    {
        $slug = $this->nonEmptyString($row['slug'] ?? null, "{$label} [slug]");
        $this->assertSlug($slug, "{$label} [slug]");

        if (isset($seen[$slug])) {
            throw new RuntimeException("{$label} reuses {$kind} slug [{$slug}].");
        }

        return $slug;
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     * @return array{roots: array<int, array<string, mixed>>, children: array<int, array<string, mixed>>, by_slug: array<string, array<string, mixed>>}
     */
    private function validateCategories(mixed $input, string $assetRoot, array &$files): array
    {
        if (! is_array($input) || ! array_is_list($input) || $input === []) {
            throw new RuntimeException('Fashion catalog [categories] must be a non-empty array.');
        }

        $bySlug = [];

        foreach ($input as $index => $row) {
            $label = 'Category '.($index + 1);

            $row = $this->assertRowArray($row, $label);

            $slug = $this->validatedRowSlug($row, $label, $bySlug, 'category');

            $name = $this->nonEmptyString($row['name'] ?? null, "{$label} [name]");
            $parent = $row['parent'] ?? null;

            if ($parent !== null && (! is_string($parent) || trim($parent) === '')) {
                throw new RuntimeException("{$label} [parent] must be null or a category slug.");
            }

            $parent = $parent === null ? null : trim($parent);
            $image = $this->resolveImage($row['image'] ?? null, $assetRoot, $files, "{$label} [image]");

            $bySlug[$slug] = ['slug' => $slug, 'name' => $name, 'parent' => $parent, 'image' => $image, 'index' => $index];
        }

        $roots = [];
        $childrenBySlug = [];

        foreach ($bySlug as $slug => $category) {
            if ($category['parent'] === null) {
                $roots[$slug] = $category;

                continue;
            }

            if ($category['parent'] === $slug) {
                throw new RuntimeException("Category [{$slug}] cannot be its own parent.");
            }

            if (! isset($bySlug[$category['parent']])) {
                throw new RuntimeException("Category [{$slug}] references missing parent [{$category['parent']}].");
            }

            if ($bySlug[$category['parent']]['parent'] !== null) {
                throw new RuntimeException("Category [{$slug}] must reference a top-level parent category.");
            }

            $childrenBySlug[$slug] = $category;
        }

        if (count($roots) !== self::PARENT_CATEGORY_COUNT) {
            throw new RuntimeException(
                'Fashion catalog must contain exactly '.self::PARENT_CATEGORY_COUNT.' parent categories, got '.count($roots).'.'
            );
        }

        if (count($childrenBySlug) !== self::CHILD_CATEGORY_COUNT) {
            throw new RuntimeException(
                'Fashion catalog must contain exactly '.self::CHILD_CATEGORY_COUNT.' child categories, got '.count($childrenBySlug).'.'
            );
        }

        foreach ($roots as $root) {
            $childCount = count(array_filter($childrenBySlug, fn (array $child): bool => $child['parent'] === $root['slug']));

            if ($childCount !== 3) {
                throw new RuntimeException("Parent category [{$root['slug']}] must contain exactly three child categories.");
            }
        }

        $roots = array_values($roots);
        $children = array_values($childrenBySlug);

        usort($roots, fn (array $a, array $b): int => $a['index'] <=> $b['index']);
        usort($children, fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return ['roots' => $roots, 'children' => $children, 'by_slug' => $bySlug];
    }

    /**
     * @param  array<string, mixed>  $categories
     * @param  array<string, array<string, mixed>>  $files
     * @return array<int, array<string, mixed>>
     */
    private function validateProducts(mixed $input, array $categories, string $assetRoot, array &$files): array
    {
        if (! is_array($input) || ! array_is_list($input)) {
            throw new RuntimeException('Fashion catalog [products] must be an array.');
        }

        if ($input === []) {
            throw new RuntimeException('Fashion catalog must contain at least one product.');
        }

        $products = [];
        $seenProductSlugs = [];
        $seenSkus = [];
        $colorMeta = [];
        $productCountsByChild = array_fill_keys(array_map(
            fn (array $child): string => $child['slug'],
            $categories['children'],
        ), 0);

        foreach ($input as $index => $row) {
            $label = 'Product '.($index + 1);

            $row = $this->assertRowArray($row, $label);

            $slug = $this->validatedRowSlug($row, $label, $seenProductSlugs, 'product');

            $seenProductSlugs[$slug] = true;
            $name = $this->nonEmptyString($row['name'] ?? null, "{$label} [name]");
            $category = $this->nonEmptyString($row['category'] ?? null, "{$label} [category]");

            if (! isset($categories['by_slug'][$category])) {
                throw new RuntimeException("{$label} references missing category [{$category}].");
            }

            if ($categories['by_slug'][$category]['parent'] === null) {
                throw new RuntimeException("{$label} category [{$category}] must be a child category.");
            }

            $productCountsByChild[$category]++;

            foreach (['description', 'material'] as $field) {
                if (! is_string($row[$field] ?? null)) {
                    throw new RuntimeException("{$label} [{$field}] must be a string.");
                }
            }

            $gallery = [];
            $galleryInput = $row['gallery'] ?? [];

            if (! is_array($galleryInput) || ! array_is_list($galleryInput)) {
                throw new RuntimeException("{$label} [gallery] must be an array of image paths.");
            }

            foreach ($galleryInput as $galleryIndex => $galleryValue) {
                $gallery[] = $this->resolveImage(
                    $galleryValue,
                    $assetRoot,
                    $files,
                    "{$label} gallery ".($galleryIndex + 1),
                );
            }

            $variantsInput = $row['variants'] ?? null;

            if (! is_array($variantsInput) || ! array_is_list($variantsInput) || $variantsInput === []) {
                throw new RuntimeException("{$label} must contain at least one variant.");
            }

            $variants = [];

            foreach ($variantsInput as $variantIndex => $variantRow) {
                $variantLabel = "{$label} variant ".($variantIndex + 1);

                if (! is_array($variantRow)) {
                    throw new RuntimeException("{$variantLabel} must be an object.");
                }

                $sku = $this->nonEmptyString($variantRow['sku'] ?? null, "{$variantLabel} [sku]");

                if (isset($seenSkus[$sku])) {
                    throw new RuntimeException("{$variantLabel} reuses SKU [{$sku}].");
                }

                $seenSkus[$sku] = true;
                $color = $this->nonEmptyString($variantRow['color'] ?? null, "{$variantLabel} [color]");
                $colorLabel = array_key_exists('colorLabel', $variantRow) && $variantRow['colorLabel'] !== null
                    ? $this->nonEmptyString($variantRow['colorLabel'], "{$variantLabel} [colorLabel]")
                    : $color;
                $size = $this->nonEmptyString($variantRow['size'] ?? null, "{$variantLabel} [size]");
                $hex = $this->nonEmptyString($variantRow['hex'] ?? null, "{$variantLabel} [hex]");

                if (! preg_match('/^#[0-9A-Fa-f]{6}$/', $hex)) {
                    throw new RuntimeException("{$variantLabel} [hex] must be a #RRGGBB color.");
                }

                $hex = strtoupper($hex);

                if (isset($colorMeta[$color])) {
                    if ($colorMeta[$color]['hex'] !== $hex || $colorMeta[$color]['label'] !== $colorLabel) {
                        throw new RuntimeException(
                            "Color [{$color}] uses conflicting hex values or labels within the catalog."
                        );
                    }
                }

                $colorMeta[$color] = ['hex' => $hex, 'label' => $colorLabel];

                if (! is_int($variantRow['price'] ?? null) || $variantRow['price'] < 0) {
                    throw new RuntimeException("{$variantLabel} [price] must be a non-negative integer.");
                }

                if (! is_int($variantRow['stock'] ?? null) || $variantRow['stock'] < 0) {
                    throw new RuntimeException("{$variantLabel} [stock] must be a non-negative integer.");
                }

                $compareAtPrice = $variantRow['compareAtPrice'] ?? null;

                if ($compareAtPrice !== null && (! is_int($compareAtPrice) || $compareAtPrice < 0)) {
                    throw new RuntimeException("{$variantLabel} [compareAtPrice] must be null or a non-negative integer.");
                }

                $image = $this->resolveImage($variantRow['image'] ?? null, $assetRoot, $files, "{$variantLabel} [image]");

                $variants[] = [
                    'sku' => $sku,
                    'color' => $color,
                    'color_label' => $colorLabel,
                    'hex' => $hex,
                    'size' => $size,
                    'price' => $variantRow['price'],
                    'stock' => $variantRow['stock'],
                    'compare_at_price' => $compareAtPrice,
                    'image' => $image,
                ];
            }

            $products[] = [
                'slug' => $slug,
                'name' => $name,
                'category' => $category,
                'description' => $row['description'],
                'material' => $row['material'],
                'gallery' => $gallery,
                'variants' => $variants,
            ];
        }

        foreach ($productCountsByChild as $childSlug => $count) {
            if ($count < 1) {
                throw new RuntimeException("Child category [{$childSlug}] must contain at least one product.");
            }
        }

        return $products;
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     * @return array{0: array<string, array<int, array<string, string>>>, 1: array<int, string>}
     */
    private function validateBanners(mixed $input, string $assetRoot, array &$files): array
    {
        if (! is_array($input) || array_is_list($input)) {
            throw new RuntimeException('Fashion catalog [banners] must be an object.');
        }

        $keys = array_keys($input);
        sort($keys);
        $single = self::SINGLE_SHOP_SLUGS;
        sort($single);
        $legacy = self::SHOP_SLUGS;
        sort($legacy);

        if ($keys === $legacy) {
            $shops = self::SHOP_SLUGS;
        } elseif ($keys === $single) {
            $shops = self::SINGLE_SHOP_SLUGS;
        } else {
            throw new RuntimeException(
                'Fashion catalog [banners] must contain either both shop keys '
                .implode(', ', self::SHOP_SLUGS)
                .' or only '.implode(', ', self::SINGLE_SHOP_SLUGS).'.'
            );
        }

        $banners = [];

        foreach ($shops as $shop) {
            $rows = $input[$shop] ?? null;

            if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== self::BANNER_COUNT) {
                throw new RuntimeException("Fashion catalog banners [{$shop}] must contain exactly ".self::BANNER_COUNT.' images.');
            }

            $banners[$shop] = [];

            foreach ($rows as $index => $value) {
                $slot = self::BANNER_LABELS[$index];
                $image = $this->resolveImage($value, $assetRoot, $files, "Banners [{$shop}] [{$slot}]");
                $banners[$shop][] = ['label' => $slot, 'image' => $image];
            }
        }

        return [$banners, $shops];
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     * @return array{file: string, data: array<string, mixed>}|null
     */
    private function validateStorefrontTemplate(string $assetRoot, array $files): ?array
    {
        $path = $assetRoot.'/'.FashionStorefrontTemplate::FILE_NAME;

        if (! is_file($path)) {
            return null;
        }

        if (! is_readable($path)) {
            throw new RuntimeException('Fashion storefront template is not readable: '.$path.'.');
        }

        $realPath = realpath($path);

        if ($realPath === false || stripos(str_replace('\\', '/', $realPath), rtrim(str_replace('\\', '/', $assetRoot), '/').'/') !== 0) {
            throw new RuntimeException('Fashion storefront template resolves outside the catalog directory.');
        }

        $raw = file_get_contents($realPath);

        if ($raw === false) {
            throw new RuntimeException('Could not read fashion storefront template: '.$realPath.'.');
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Fashion storefront template is not valid JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Fashion storefront template must be a JSON object.');
        }

        try {
            $normalized = (new FashionStorefrontTemplate)->normalize($data, $files);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Fashion storefront template is invalid: '.$exception->getMessage(), 0, $exception);
        }

        return [
            'file' => $realPath,
            'data' => $normalized,
        ];
    }

    /**
     * @param  array{roots: array<int, array<string, mixed>>, children: array<int, array<string, mixed>>, by_slug: array<string, array<string, mixed>>}  $categories
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<string, array<string, mixed>>  $files
     * @return array<string, int>
     */
    private function buildStats(array $categories, array $products, array $files): array
    {
        $variantCount = array_sum(array_map(fn (array $product): int => count($product['variants']), $products));

        return [
            'categories' => count($categories['roots']) + count($categories['children']),
            'parents' => count($categories['roots']),
            'children' => count($categories['children']),
            'products' => count($products),
            'variants' => $variantCount,
            'unique_files' => count($files),
            'total_bytes' => array_sum(array_map(fn (array $file): int => $file['size'], $files)),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     */
    private function resolveImage(mixed $value, string $assetRoot, array &$files, string $label): string
    {
        $relative = $this->nonEmptyString($value, $label);
        $normalized = str_replace('\\', '/', $relative);

        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized)) {
            throw new RuntimeException("{$label} must be a path relative to the fashion-demo directory.");
        }

        $segments = explode('/', $normalized);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("{$label} contains an invalid path segment.");
            }
        }

        if (strtolower(pathinfo($normalized, PATHINFO_EXTENSION)) !== 'webp') {
            throw new RuntimeException("{$label} must reference a WebP file: {$relative}.");
        }

        $absolute = realpath($assetRoot.'/'.$normalized);
        $rootPrefix = rtrim(str_replace('\\', '/', $assetRoot), '/').'/';

        if ($absolute === false || ! is_file($absolute) || ! is_readable($absolute)) {
            throw new RuntimeException("{$label} file is missing or unreadable: {$relative}.");
        }

        $absoluteNormalized = str_replace('\\', '/', $absolute);

        if (stripos($absoluteNormalized, $rootPrefix) !== 0) {
            throw new RuntimeException("{$label} resolves outside the fashion-demo directory: {$relative}.");
        }

        $size = filesize($absolute);

        if ($size === false || $size < 1) {
            throw new RuntimeException("{$label} file is empty: {$relative}.");
        }

        $handle = fopen($absolute, 'rb');

        if ($handle === false) {
            throw new RuntimeException("{$label} file could not be opened: {$relative}.");
        }

        $header = (string) fread($handle, 12);
        fclose($handle);

        if (strlen($header) < 12 || substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WEBP') {
            throw new RuntimeException("{$label} is not a WebP image: {$relative}.");
        }

        if (! isset($files[$normalized])) {
            $files[$normalized] = [
                'relative' => $normalized,
                'path' => $absolute,
                'hash' => hash_file('sha256', $absolute),
                'size' => $size,
            ];
        }

        return $normalized;
    }

    private function nonEmptyString(mixed $value, string $label): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("{$label} must be a non-empty string.");
        }

        return trim($value);
    }

    private function assertSlug(string $slug, string $label): void
    {
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            throw new RuntimeException("{$label} must be a lowercase ASCII slug.");
        }
    }
}
