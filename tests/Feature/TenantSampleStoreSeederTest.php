<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Database\Factories\TenantFactory;
use Database\Seeders\TenantSampleStoreSeeder;
use Illuminate\Support\Facades\Event;
use Tests\TenantApiTestCase;

class TenantSampleStoreSeederTest extends TenantApiTestCase
{
    public function test_it_seeds_one_complete_sample_product_and_stays_idempotent(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        tenancy()->initialize($tenant);

        try {
            app(TenantSampleStoreSeeder::class)->run();
            app(TenantSampleStoreSeeder::class)->run();

            $this->assertSame(1, Category::query()->count());
            $this->assertSame(1, Product::query()->count());
            $this->assertSame(2, ProductVariant::query()->count());
            $this->assertSame(1, Media::query()->count());
            $this->assertSame(1, ProductImage::query()->count());

            $product = Product::query()->firstOrFail();

            $this->assertSame('san-pham-mau', $product->slug);
            $this->assertSame('Sản phẩm mẫu', $product->name);
            $this->assertNotNull($product->description);
            $this->assertNotNull($product->brand);
            $this->assertSame('Việt Nam', $product->specs['origin'] ?? null);
            $this->assertTrue($product->is_active);
            $this->assertSame(['SAMPLE-001', 'SAMPLE-002'], ProductVariant::query()->orderBy('sku')->pluck('sku')->all());
        } finally {
            tenancy()->end();
        }
    }
}
