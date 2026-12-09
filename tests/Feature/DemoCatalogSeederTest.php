<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Database\Seeders\DemoCatalogSeeder;
use Tests\TenantApiTestCase;

class DemoCatalogSeederTest extends TenantApiTestCase
{
    public function test_it_seeds_namespaced_rows_idempotently_and_keeps_manual_edits(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');

        tenancy()->initialize($tenant);

        try {
            $first = app(DemoCatalogSeeder::class)->seedRows('bep-nha', $this->rows());

            $this->assertSame(2, $first['categories']);
            $this->assertSame(2, $first['products_created']);
            $this->assertSame(3, $first['variants_created']);

            $product = Product::query()->where('slug', 'demo-bep-nha-noi-chien-khong-dau')->firstOrFail();
            $this->assertSame('Nồi chiên không dầu', $product->name);
            $this->assertSame('Nhà bếp', $product->category->name);
            $this->assertSame('1190000.00', $product->base_price);

            $variantRows = $product->variants()->orderBy('id')->get();
            $this->assertSame(
                [
                    [DemoCatalogSeeder::DIMENSION_LABEL => 'Đen'],
                    [DemoCatalogSeeder::DIMENSION_LABEL => 'Trắng'],
                ],
                $variantRows->map->options_summary->all()
            );
            $this->assertSame(
                $variantRows->min(fn (ProductVariant $variant): int => (int) $variant->price),
                (int) $product->base_price
            );

            $outOfStock = $variantRows->firstWhere('sku', 'DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-TRANG');
            $this->assertSame(0, $outOfStock->stock_quantity);

            if (is_file(public_path('demo-media/bep-nha.png'))) {
                $representative = Product::query()
                    ->where('slug', 'demo-bep-nha-bo-noi-gang-trang-men-3-mon')
                    ->firstOrFail();

                $this->assertSame(1, Media::query()->count());
                $this->assertSame(1, ProductImage::query()->count());
                $this->assertSame('demo-media/bep-nha.png', $representative->thumbnail()->firstOrFail()->media->path);
                $this->assertNull($product->thumbnail()->first());
            }

            $product->update(['name' => 'Tên chỉnh tay']);
            $product->variants()
                ->where('sku', 'DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-DEN')
                ->update(['price' => 999000]);

            $second = app(DemoCatalogSeeder::class)->seedRows('bep-nha', $this->rows());

            $this->assertSame(0, $second['products_created']);
            $this->assertSame(2, $second['products_existing']);
            $this->assertSame(0, $second['variants_created']);
            $this->assertSame('Tên chỉnh tay', $product->fresh()->name);
            $this->assertSame(
                '999000.00',
                $product->variants()->where('sku', 'DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-DEN')->firstOrFail()->price
            );
            $this->assertSame(2, Product::query()->count());
            $this->assertSame(3, ProductVariant::query()->count());

            if (is_file(public_path('demo-media/bep-nha.png'))) {
                $this->assertSame(1, Media::query()->count());
                $this->assertSame(1, ProductImage::query()->count());
            }
        } finally {
            tenancy()->end();
        }
    }

    public function test_storefront_exposes_the_seeded_prices_and_out_of_stock_availability(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');

        tenancy()->initialize($tenant);
        app(DemoCatalogSeeder::class)->seedRows('bep-nha', $this->rows());
        tenancy()->end();

        $response = $this->getJson($this->tenantUrl($domain, 'products/demo-bep-nha-noi-chien-khong-dau'));
        $response->assertOk()
            ->assertJsonPath('data.slug', 'demo-bep-nha-noi-chien-khong-dau')
            ->assertJsonPath('data.base_price', '1190000.00')
            ->assertJsonPath('data.thumbnail', null);

        $variants = collect($response->json('data.variants'))->keyBy('sku');

        $this->assertSame(0, $variants['DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-TRANG']['stock_quantity']);
        $this->assertSame(0, $variants['DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-TRANG']['available']);
        $this->assertSame(12, $variants['DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-DEN']['available']);
        $this->assertSame('1590000.00', $variants['DEMO-BEP-NHA-NOI-CHIEN-KHONG-DAU-DEN']['compare_at_price']);

        $this->getJson($this->tenantUrl($domain, 'products'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        if (is_file(public_path('demo-media/bep-nha.png'))) {
            $this->getJson($this->tenantUrl($domain, 'products/demo-bep-nha-bo-noi-gang-trang-men-3-mon'))
                ->assertOk()
                ->assertJsonPath('data.thumbnail.media.path', 'demo-media/bep-nha.png');
        }
    }

    public function test_the_shared_demo_catalog_file_seeds_both_profiles_without_collisions(): void
    {
        if (! is_file(DemoCatalogSeeder::dataPath())) {
            $this->markTestSkipped('database/seeders/data/demo-catalog.json is owned by the OpenCode data task and is not present.');
        }

        [$tenant] = $this->actingAsTenantRole('owner');

        tenancy()->initialize($tenant);

        try {
            $bepNha = app(DemoCatalogSeeder::class)->seedProfile('bep-nha');
            $gocSo = app(DemoCatalogSeeder::class)->seedProfile('goc-so');

            $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, $bepNha['products_created']);
            $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, $gocSo['products_created']);
            $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, Product::query()->where('slug', 'like', 'demo-bep-nha-%')->count());
            $this->assertSame(DemoCatalogSeeder::ROWS_PER_PROFILE, Product::query()->where('slug', 'like', 'demo-goc-so-%')->count());
            $this->assertSame(40, Product::query()->count());

            $expectedImages = collect(DemoCatalogSeeder::PROFILES)
                ->filter(fn (string $profile): bool => is_file(public_path('demo-media/'.$profile.'.png')))
                ->count();
            $this->assertSame($expectedImages, Media::query()->count());
            $this->assertSame($expectedImages, ProductImage::query()->count());

            app(DemoCatalogSeeder::class)->seedProfile('bep-nha');

            $this->assertSame(40, Product::query()->count());
        } finally {
            tenancy()->end();
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(): array
    {
        return [
            [
                'slug' => 'noi-chien-khong-dau',
                'name' => 'Nồi chiên không dầu',
                'description' => 'Nồi chiên không dầu dung tích 5 lít.',
                'category' => 'Nhà bếp',
                'variants' => [
                    ['key' => 'den', 'label' => 'Đen', 'price' => 1290000, 'compare_at_price' => 1590000, 'stock' => 12],
                    ['key' => 'trang', 'label' => 'Trắng', 'price' => 1190000, 'compare_at_price' => null, 'stock' => 0],
                ],
            ],
            [
                'slug' => 'bo-noi-gang-trang-men-3-mon',
                'name' => 'Bộ nồi gang tráng men 3 món',
                'description' => 'Ba cỡ nồi gang tráng men giữ nhiệt lâu.',
                'category' => 'Nồi chảo',
                'variants' => [
                    ['key' => '3-mon', 'label' => 'Bộ 3 món', 'price' => 949000, 'compare_at_price' => 1150000, 'stock' => 5],
                ],
            ],
        ];
    }
}
