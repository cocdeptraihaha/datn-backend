<?php

namespace App\Services\Fashion;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FashionCatalogImporter
{
    public function __construct(
        private readonly FashionMediaStore $media,
        private readonly FashionR2Uploader $r2Uploader,
    ) {}

    /**
     * Import a validated catalog into the current tenant context, then build Puck pages.
     *
     * @param  array<string, mixed>  $catalog  Output of FashionCatalogValidator::validate().
     * @return array<string, mixed>
     */
    public function import(string $shopSlug, array $catalog, bool $r2 = false): array
    {
        if (! in_array($shopSlug, FashionCatalogValidator::SHOP_SLUGS, true)) {
            throw new RuntimeException("Unknown fashion shop [{$shopSlug}].");
        }

        if (! tenancy()->initialized) {
            throw new RuntimeException('FashionCatalogImporter::import must run inside an initialized tenant context.');
        }

        $tenantId = (string) tenant('id');

        if ($tenantId !== $shopSlug) {
            throw new RuntimeException("Fashion shop [{$shopSlug}] does not match tenant context [{$tenantId}].");
        }

        $this->media->flush();

        $files = $catalog['files'];
        $mediaByPath = [];
        $stats = [
            'categories' => ['created' => 0, 'existing' => 0],
            'attributes' => ['created' => 0, 'values_created' => 0, 'values_existing' => 0],
            'products' => ['created' => 0, 'existing' => 0, 'total' => count($catalog['products'])],
            'variants' => ['created' => 0, 'existing' => 0],
            'variant_attributes' => ['created' => 0, 'existing' => 0],
            'media' => ['unique_files' => 0, 'created' => 0, 'reused' => 0, 'bytes' => 0],
            'product_images' => ['created' => 0, 'existing' => 0],
            'gallery_images' => ['created' => 0, 'existing' => 0],
            'r2_preupload' => null,
            'banners' => ['count' => 0, 'urls' => []],
            'pages_built' => false,
        ];
        $created = [
            'categories' => [],
            'products' => [],
            'variants' => [],
            'media' => [],
            'product_images' => [],
        ];

        $mediaFor = function (string $relative, string $altText) use ($files, $tenantId, $r2, &$mediaByPath, &$stats, &$created): Media {
            if (isset($mediaByPath[$relative])) {
                return $mediaByPath[$relative];
            }

            if (! isset($files[$relative])) {
                throw new RuntimeException("Fashion catalog image [{$relative}] was not validated.");
            }

            $stored = $this->media->store($tenantId, $r2, $files[$relative], $altText);

            if ($stored['created']) {
                $stats['media']['created']++;
                $created['media'][] = (int) $stored['media']->id;
            } else {
                $stats['media']['reused']++;
            }

            $stats['media']['unique_files']++;
            $stats['media']['bytes'] += (int) $files[$relative]['size'];
            $mediaByPath[$relative] = $stored['media'];

            return $mediaByPath[$relative];
        };

        if ($r2) {
            $stats['r2_preupload'] = $this->preuploadR2($catalog, $shopSlug, $tenantId);
        }

        $categoryModels = [];

        foreach ($catalog['categories'] as $row) {
            DB::transaction(function () use ($row, &$categoryModels, $mediaFor, &$stats, &$created): void {
                $media = $mediaFor($row['image'], 'Danh mục '.$row['name']);
                $parentId = null;

                if ($row['parent'] !== null) {
                    if (! isset($categoryModels[$row['parent']])) {
                        throw new RuntimeException("Category [{$row['slug']}] parent [{$row['parent']}] has not been created.");
                    }

                    $parentId = $categoryModels[$row['parent']]->id;
                }

                $category = Category::query()->firstOrCreate(
                    ['slug' => $row['slug']],
                    [
                        'name' => $row['name'],
                        'parent_id' => $parentId,
                        'media_id' => $media->id,
                    ],
                );

                if ($category->wasRecentlyCreated) {
                    $stats['categories']['created']++;
                    $created['categories'][] = (int) $category->id;
                } else {
                    $stats['categories']['existing']++;
                }

                $categoryModels[$row['slug']] = $category;
            });
        }

        $colorAttr = Attribute::query()->firstOrCreate(
            ['code' => 'color'],
            ['name' => 'Màu sắc', 'type' => 'color'],
        );
        $sizeAttr = Attribute::query()->firstOrCreate(
            ['code' => 'size'],
            ['name' => 'Kích cỡ', 'type' => 'select'],
        );

        if ($colorAttr->wasRecentlyCreated) {
            $stats['attributes']['created']++;
        }

        if ($sizeAttr->wasRecentlyCreated) {
            $stats['attributes']['created']++;
        }

        $colorValues = [];
        $sizeValues = [];

        foreach ($catalog['products'] as $row) {
            $this->importProduct(
                $row,
                $categoryModels,
                $colorAttr,
                $sizeAttr,
                $colorValues,
                $sizeValues,
                $mediaFor,
                $stats,
                $created,
            );
        }

        $bannerUrls = [];

        foreach ($catalog['banners'][$shopSlug] as $banner) {
            $media = $mediaFor($banner['image'], 'Banner '.$shopSlug.' '.$banner['label']);
            $url = trim((string) $media->url);

            if ($url === '') {
                throw new RuntimeException("Banner [{$banner['label']}] for [{$shopSlug}] has no resolved URL.");
            }

            $bannerUrls[] = $url;
        }

        $homepageTemplate = $this->homepageTemplate($shopSlug, $catalog, $mediaFor);
        $this->buildPages($shopSlug, $bannerUrls, $homepageTemplate);

        $stats['banners'] = ['count' => count($bannerUrls), 'urls' => $bannerUrls];
        $stats['pages_built'] = true;

        StorefrontCache::invalidate();

        return [
            'shop' => $shopSlug,
            'tenant_id' => $tenantId,
            'storage' => $r2 ? 'r2' : 'local',
            'stats' => $stats,
            'created' => $created,
            'banner_urls' => $bannerUrls,
            'pages_built' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, Category>  $categoryModels
     * @param  array<string, AttributeValue>  $colorValues
     * @param  array<string, AttributeValue>  $sizeValues
     * @param  callable(string, string): Media  $mediaFor
     * @param  array<string, mixed>  $stats
     * @param  array<string, array<int, int>>  $created
     */
    private function importProduct(
        array $row,
        array $categoryModels,
        Attribute $colorAttr,
        Attribute $sizeAttr,
        array &$colorValues,
        array &$sizeValues,
        callable $mediaFor,
        array &$stats,
        array &$created,
    ): void {
        DB::transaction(function () use ($row, $categoryModels, $colorAttr, $sizeAttr, &$colorValues, &$sizeValues, $mediaFor, &$stats, &$created): void {
            $category = $categoryModels[$row['category']] ?? Category::query()->where('slug', $row['category'])->first();

            if ($category === null) {
                throw new RuntimeException("Product [{$row['slug']}] category [{$row['category']}] is missing.");
            }

            $basePrice = min(array_map(fn (array $variant): int => (int) $variant['price'], $row['variants']));

            $product = Product::query()->firstOrCreate(
                ['slug' => $row['slug']],
                [
                    'category_id' => $category->id,
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'brand' => null,
                    'base_price' => $basePrice,
                    'specs' => ['material' => $row['material']],
                    'is_active' => true,
                ],
            );

            if ($product->wasRecentlyCreated) {
                $stats['products']['created']++;
                $created['products'][] = (int) $product->id;
            } else {
                $stats['products']['existing']++;
            }

            $thumbnailMedia = $mediaFor($row['variants'][0]['image'], $row['name'].' - ảnh chính');
            $thumbnail = ProductImage::query()
                ->where('product_id', $product->id)
                ->whereNull('variant_id')
                ->where('is_thumbnail', true)
                ->first();

            if ($thumbnail === null) {
                $thumbnail = ProductImage::query()->create([
                    'product_id' => $product->id,
                    'variant_id' => null,
                    'media_id' => $thumbnailMedia->id,
                    'is_thumbnail' => true,
                    'sort_order' => 0,
                ]);
                $stats['product_images']['created']++;
                $created['product_images'][] = (int) $thumbnail->id;
            } else {
                $stats['product_images']['existing']++;
            }

            foreach ($row['variants'] as $index => $variantRow) {
                $media = $mediaFor(
                    $variantRow['image'],
                    $row['name'].' - '.$variantRow['color_label'].' '.$variantRow['size'],
                );

                if (! isset($colorValues[$variantRow['color']])) {
                    $value = AttributeValue::query()->firstOrCreate(
                        ['attribute_id' => $colorAttr->id, 'value' => $variantRow['color']],
                        ['label' => $variantRow['color_label'], 'color_code' => $variantRow['hex']],
                    );
                    $value->wasRecentlyCreated
                        ? $stats['attributes']['values_created']++
                        : $stats['attributes']['values_existing']++;
                    $colorValues[$variantRow['color']] = $value;
                }

                if (! isset($sizeValues[$variantRow['size']])) {
                    $value = AttributeValue::query()->firstOrCreate(
                        ['attribute_id' => $sizeAttr->id, 'value' => $variantRow['size']],
                        ['label' => $variantRow['size']],
                    );
                    $value->wasRecentlyCreated
                        ? $stats['attributes']['values_created']++
                        : $stats['attributes']['values_existing']++;
                    $sizeValues[$variantRow['size']] = $value;
                }

                $variant = ProductVariant::query()->firstOrCreate(
                    ['sku' => $variantRow['sku']],
                    [
                        'product_id' => $product->id,
                        'price' => $variantRow['price'],
                        'compare_at_price' => $variantRow['compare_at_price'] ?? null,
                        'stock_quantity' => $variantRow['stock'],
                        'options_summary' => [
                            'color' => $variantRow['color_label'],
                            'size' => $variantRow['size'],
                        ],
                        'is_active' => true,
                    ],
                );

                if ((int) $variant->product_id !== (int) $product->id) {
                    throw new RuntimeException("SKU [{$variantRow['sku']}] already belongs to another product.");
                }

                if ($variant->wasRecentlyCreated) {
                    $stats['variants']['created']++;
                    $created['variants'][] = (int) $variant->id;
                } else {
                    $stats['variants']['existing']++;
                }

                $relations = [
                    [$colorAttr, $colorValues[$variantRow['color']]],
                    [$sizeAttr, $sizeValues[$variantRow['size']]],
                ];

                foreach ($relations as [$attribute, $value]) {
                    $relation = VariantAttributeValue::query()->firstOrCreate(
                        ['variant_id' => $variant->id, 'attribute_id' => $attribute->id],
                        ['attribute_value_id' => $value->id],
                    );
                    $relation->wasRecentlyCreated
                        ? $stats['variant_attributes']['created']++
                        : $stats['variant_attributes']['existing']++;
                }

                $image = ProductImage::query()
                    ->where('product_id', $product->id)
                    ->where('variant_id', $variant->id)
                    ->first();

                if ($image === null) {
                    $image = ProductImage::query()->create([
                        'product_id' => $product->id,
                        'variant_id' => $variant->id,
                        'media_id' => $media->id,
                        'is_thumbnail' => false,
                        'sort_order' => $index + 1,
                    ]);
                    $stats['product_images']['created']++;
                    $created['product_images'][] = (int) $image->id;
                } else {
                    $stats['product_images']['existing']++;
                }
            }

            $seenGalleryMedia = [];

            foreach ($row['gallery'] ?? [] as $galleryIndex => $galleryRelative) {
                $media = $mediaFor($galleryRelative, $row['name'].' - ảnh phụ '.($galleryIndex + 1));

                if (isset($seenGalleryMedia[$media->id])) {
                    continue;
                }

                $seenGalleryMedia[$media->id] = true;
                $galleryImage = ProductImage::query()
                    ->where('product_id', $product->id)
                    ->whereNull('variant_id')
                    ->where('is_thumbnail', false)
                    ->where('media_id', $media->id)
                    ->first();

                if ($galleryImage === null) {
                    $galleryImage = ProductImage::query()->create([
                        'product_id' => $product->id,
                        'variant_id' => null,
                        'media_id' => $media->id,
                        'is_thumbnail' => false,
                        'sort_order' => 100 + $galleryIndex,
                    ]);
                    $stats['gallery_images']['created']++;
                    $stats['product_images']['created']++;
                    $created['product_images'][] = (int) $galleryImage->id;
                } else {
                    $stats['gallery_images']['existing']++;
                    $stats['product_images']['existing']++;
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array{uploaded: int, skipped: int}
     */
    private function preuploadR2(array $catalog, string $shopSlug, string $tenantId): array
    {
        $filesByHash = [];

        foreach ($this->shopFiles($catalog, $shopSlug) as $file) {
            $filesByHash[$file['hash']] ??= $file;
        }

        $keys = [];

        foreach (array_keys($filesByHash) as $hash) {
            $keys[$hash] = FashionR2Uploader::objectKey($tenantId, (string) $hash);
        }

        $existingPaths = $keys === []
            ? []
            : Media::query()
                ->where('disk', 'r2')
                ->whereIn('path', array_values($keys))
                ->pluck('path')
                ->flip()
                ->all();

        $pending = [];

        foreach ($filesByHash as $hash => $file) {
            if (! isset($existingPaths[$keys[$hash]])) {
                $pending[$hash] = $file;
            }
        }

        if ($pending === []) {
            return ['uploaded' => 0, 'skipped' => count($filesByHash)];
        }

        $result = $this->r2Uploader->preupload($tenantId, $pending);
        $this->media->markPreuploaded($result['keys']);

        return [
            'uploaded' => $result['uploaded'],
            'skipped' => count($filesByHash) - count($pending),
        ];
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<int, array<string, mixed>>
     */
    private function shopFiles(array $catalog, string $shopSlug): array
    {
        $files = [];
        $add = function (string $relative) use (&$files, $catalog): void {
            if (isset($catalog['files'][$relative])) {
                $files[$relative] = $catalog['files'][$relative];
            }
        };

        foreach ($catalog['categories'] as $category) {
            $add($category['image']);
        }

        foreach ($catalog['products'] as $product) {
            foreach ($product['variants'] as $variant) {
                $add($variant['image']);
            }

            foreach ($product['gallery'] ?? [] as $galleryImage) {
                $add($galleryImage);
            }
        }

        foreach ($catalog['banners'][$shopSlug] ?? [] as $banner) {
            $add($banner['image']);
        }

        return array_values($files);
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @param  callable(string, string): Media  $mediaFor
     * @return array<string, mixed>|null
     */
    private function homepageTemplate(string $shopSlug, array $catalog, callable $mediaFor): ?array
    {
        $template = $catalog['storefront'] ?? null;

        if (! is_array($template) || ! is_array($template['data'] ?? null)) {
            return null;
        }

        if ($shopSlug !== 'nhip-daily' || ($catalog['shops'] ?? null) !== FashionCatalogValidator::SINGLE_SHOP_SLUGS) {
            throw new RuntimeException('Storefront homepage templates are supported only for single-shop NHỊP Daily imports.');
        }

        return (new FashionStorefrontTemplate)->finalize(
            $template['data'],
            function (string $relative, string $alt) use ($mediaFor): array {
                $fallbackAlt = $alt !== '' ? $alt : 'NHỊP Daily - '.basename($relative);
                $media = $mediaFor($relative, $fallbackAlt);

                return [
                    'mediaId' => (int) $media->id,
                    'alt' => $alt !== '' ? $alt : (string) ($media->alt_text ?? $fallbackAlt),
                ];
            },
        );
    }

    /**
     * @param  array<int, string>  $bannerUrls
     * @param  array<string, mixed>|null  $homepageTemplate
     */
    private function buildPages(string $shopSlug, array $bannerUrls, ?array $homepageTemplate = null): void
    {
        if (count($bannerUrls) !== FashionCatalogValidator::BANNER_COUNT) {
            throw new RuntimeException(
                'FashionPages requires exactly '.FashionCatalogValidator::BANNER_COUNT.' resolved banner URLs.'
            );
        }

        $key = 'App\\Services\\Fashion\\FashionPages';
        $builder = null;

        if (app()->bound($key) || class_exists($key)) {
            $builder = app($key);
        }

        if (! is_object($builder) || ! method_exists($builder, 'build')) {
            throw new RuntimeException('App\\Services\\Fashion\\FashionPages is unavailable to build storefront pages.');
        }

        $builder->build($shopSlug, array_values($bannerUrls), $homepageTemplate);
    }
}
