<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class DemoCatalogSeeder extends Seeder
{
    public const PROFILES = ['bep-nha', 'goc-so'];

    public const PROFILE_LABELS = [
        'bep-nha' => 'Bếp Nhà',
        'goc-so' => 'Góc Số',
    ];

    public const ROWS_PER_PROFILE = 20;

    public const DIMENSION_LABEL = 'Phiên bản';

    public const REPRESENTATIVE_SLUGS = [
        'bep-nha' => 'bo-noi-gang-trang-men-3-mon',
        'goc-so' => 'gia-do-dien-thoai-nhom-de-ban',
    ];

    public function run(): void
    {
        throw new RuntimeException(
            'DemoCatalogSeeder requires an explicit profile. Use the demo-catalog:seed command or call seedProfile().'
        );
    }

    /**
     * @return array{profile: string, categories: int, products_created: int, products_existing: int, variants_created: int}
     */
    public function seedProfile(string $profile): array
    {
        return $this->seedRows($profile, $this->profileRows($profile));
    }

    /**
     * Apply one profile's rows to the current tenant connection.
     *
     * Every identifier is derived from the profile and the row itself, so a
     * rerun only creates missing rows and never overwrites manual edits.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{profile: string, categories: int, products_created: int, products_existing: int, variants_created: int}
     */
    public function seedRows(string $profile, array $rows): array
    {
        $this->assertProfile($profile);
        $this->assertRows($profile, $rows, requireFullProfile: false);

        $stats = [
            'profile' => $profile,
            'categories' => 0,
            'products_created' => 0,
            'products_existing' => 0,
            'variants_created' => 0,
        ];

        DB::transaction(function () use ($profile, $rows, &$stats): void {
            $media = $this->profileMedia($profile);
            $representativeSlug = self::REPRESENTATIVE_SLUGS[$profile];

            foreach ($rows as $row) {
                $category = Category::firstOrCreate(
                    ['slug' => $this->categoryIdentifier($profile, $row['category'])],
                    ['name' => $row['category']],
                );

                if ($category->wasRecentlyCreated) {
                    $stats['categories']++;
                }

                $product = Product::firstOrCreate(
                    ['slug' => $this->productIdentifier($profile, $row['slug'])],
                    [
                        'category_id' => $category->id,
                        'name' => $row['name'],
                        'description' => $row['description'],
                        'base_price' => $this->lowestPrice($row['variants']),
                        'is_active' => true,
                    ],
                );

                $product->wasRecentlyCreated
                    ? $stats['products_created']++
                    : $stats['products_existing']++;

                if ($product->wasRecentlyCreated && $media !== null && $row['slug'] === $representativeSlug) {
                    ProductImage::firstOrCreate(
                        ['product_id' => $product->id, 'media_id' => $media->id],
                        ['is_thumbnail' => true, 'sort_order' => 0],
                    );
                }

                foreach ($row['variants'] as $variant) {
                    $created = ProductVariant::firstOrCreate(
                        ['sku' => $this->variantIdentifier($profile, $row['slug'], $variant['key'])],
                        [
                            'product_id' => $product->id,
                            'price' => $variant['price'],
                            'compare_at_price' => $variant['compare_at_price'],
                            'stock_quantity' => $variant['stock'],
                            'options_summary' => [self::DIMENSION_LABEL => $variant['label']],
                            'is_active' => true,
                        ],
                    );

                    if ($created->wasRecentlyCreated) {
                        $stats['variants_created']++;
                    }
                }
            }
        });

        return $stats;
    }

    public static function dataPath(): string
    {
        return base_path('database/seeders/data/demo-catalog.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function profileRows(string $profile): array
    {
        $this->assertProfile($profile);

        $path = self::dataPath();

        if (! File::isFile($path)) {
            throw new RuntimeException("Demo catalog data file is missing: {$path}.");
        }

        try {
            $data = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Demo catalog data is not valid JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($data) || ! array_key_exists($profile, $data) || ! is_array($data[$profile])) {
            throw new RuntimeException("Demo catalog data has no [{$profile}] profile.");
        }

        $rows = array_values($data[$profile]);
        $this->assertRows($profile, $rows, requireFullProfile: true);

        return $rows;
    }

    private function assertProfile(string $profile): void
    {
        if (! in_array($profile, self::PROFILES, true)) {
            throw new RuntimeException(
                'Unknown demo profile ['.$profile.']. Expected one of: '.implode(', ', self::PROFILES).'.'
            );
        }
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private function assertRows(string $profile, array $rows, bool $requireFullProfile): void
    {
        if ($requireFullProfile && count($rows) !== self::ROWS_PER_PROFILE) {
            throw new RuntimeException(
                "Demo profile [{$profile}] must contain exactly ".self::ROWS_PER_PROFILE.' rows, got '.count($rows).'.'
            );
        }

        $seenSlugs = [];

        foreach ($rows as $index => $row) {
            $label = $profile.' row '.($index + 1);

            if (! is_array($row)) {
                throw new RuntimeException("{$label} must be an object.");
            }

            foreach (['slug', 'name', 'description', 'category'] as $field) {
                if (! is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                    throw new RuntimeException("{$label} is missing a non-empty [{$field}] string.");
                }
            }

            if (isset($seenSlugs[$row['slug']])) {
                throw new RuntimeException("{$label} reuses slug [{$row['slug']}].");
            }

            $seenSlugs[$row['slug']] = true;

            $variants = $row['variants'] ?? null;

            if (! is_array($variants) || count($variants) < 1 || count($variants) > 2) {
                throw new RuntimeException("{$label} must have one or two variants.");
            }

            $seenKeys = [];

            foreach ($variants as $variantIndex => $variant) {
                $variantLabel = $label.' variant '.($variantIndex + 1);

                if (! is_array($variant)) {
                    throw new RuntimeException("{$variantLabel} must be an object.");
                }

                foreach (['key', 'label'] as $field) {
                    if (! is_string($variant[$field] ?? null) || trim($variant[$field]) === '') {
                        throw new RuntimeException("{$variantLabel} is missing a non-empty [{$field}] string.");
                    }
                }

                if (isset($seenKeys[$variant['key']])) {
                    throw new RuntimeException("{$variantLabel} reuses key [{$variant['key']}] inside the same product.");
                }

                $seenKeys[$variant['key']] = true;

                if (! is_int($variant['price'] ?? null) || $variant['price'] < 0) {
                    throw new RuntimeException("{$variantLabel} price must be a non-negative integer.");
                }

                $compareAt = $variant['compare_at_price'] ?? null;

                if ($compareAt !== null && (! is_int($compareAt) || $compareAt <= $variant['price'])) {
                    throw new RuntimeException("{$variantLabel} compare_at_price must be null or an integer greater than price.");
                }

                if (! is_int($variant['stock'] ?? null) || $variant['stock'] < 0) {
                    throw new RuntimeException("{$variantLabel} stock must be a non-negative integer.");
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function lowestPrice(array $variants): int
    {
        return (int) min(array_map(fn (array $variant): int => $variant['price'], $variants));
    }

    private function profileMedia(string $profile): ?Media
    {
        $path = 'demo-media/'.$profile.'.png';
        $file = public_path($path);

        if (! is_file($file)) {
            return null;
        }

        return Media::firstOrCreate(
            ['path' => $path],
            [
                'disk' => 'public',
                'url' => url($path),
                'mime_type' => 'image/png',
                'size_bytes' => (int) filesize($file),
                'alt_text' => self::PROFILE_LABELS[$profile].' - ảnh minh họa cửa hàng',
            ],
        );
    }

    private function categoryIdentifier(string $profile, string $category): string
    {
        return 'demo-'.$profile.'-'.Str::slug($category);
    }

    private function productIdentifier(string $profile, string $slug): string
    {
        return 'demo-'.$profile.'-'.Str::slug($slug);
    }

    private function variantIdentifier(string $profile, string $productSlug, string $variantKey): string
    {
        return Str::upper('demo-'.$profile.'-'.Str::slug($productSlug).'-'.Str::slug($variantKey));
    }
}
