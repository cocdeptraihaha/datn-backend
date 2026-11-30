<?php

namespace Tests\Feature\Contract;

use App\Models\Media;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TenantApiTestCase;

final class StorefrontImageCacheTest extends TenantApiTestCase
{
    private ?string $cachePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePath = storage_path('framework/testing/storefront-image-cache-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($this->cachePath);

        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->cachePath,
            'cache.stores.file.lock_path' => $this->cachePath,
        ]);

        Cache::purge('file');
    }

    protected function tearDown(): void
    {
        if ($this->cachePath !== null) {
            $resolvedCachePath = realpath($this->cachePath);
            $expectedCachePath = realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR.basename($this->cachePath);

            if ($resolvedCachePath !== false
                && str_starts_with(basename($this->cachePath), 'storefront-image-cache-')
                && $resolvedCachePath === $expectedCachePath
                && realpath(dirname($this->cachePath)) === realpath(storage_path('framework/testing'))) {
                File::deleteDirectory($this->cachePath);
            }
        }

        $this->cachePath = null;

        parent::tearDown();
    }

    public function test_missing_generation_key_does_not_resurface_stale_storefront_image(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');

        $product = Product::create([
            'name' => 'Test product',
            'slug' => 'test-product',
            'base_price' => 100,
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'catalog-004-'.bin2hex(random_bytes(4)),
            'price' => 12345,
            'is_active' => true,
        ]);

        $list = $this->tenantUrl($domain, 'products?per_page=8&sort=latest');
        $detail = $this->tenantUrl($domain, 'products/'.$product->slug);

        $this->getJson($list)
            ->assertOk()
            ->assertJsonPath('data.0.thumbnail', null);
        $this->getJson($detail)
            ->assertOk()
            ->assertJsonPath('data.thumbnail', null);

        $this->attachGalleryImage($product);
        $this->attachThumbnail($product);

        $this->assertCatalogPayloads($list, $detail, $variant);
        $this->assertCatalogPayloads($list, $detail, $variant);

        $this->assertTrue(Cache::forget('tenant_'.$tenant->id.'_storefront_generation'));

        $this->assertCatalogPayloads($list, $detail, $variant);
        $this->assertCatalogPayloads($list, $detail, $variant);
    }

    private function assertCatalogPayloads(string $list, string $detail, ProductVariant $variant): void
    {
        $this->getJson($list)
            ->assertOk()
            ->assertJsonPath('data.0.thumbnail.media.url', 'https://example.test/catalog.png')
            ->assertJsonPath('data.0.images.0.media.url', 'https://example.test/gallery.png')
            ->assertJsonPath('data.0.variants.0.sku', $variant->sku)
            ->assertJsonPath('data.0.variants.0.price', static fn ($price) => is_numeric($price) && (float) $price === 12345.0);

        $this->getJson($detail)
            ->assertOk()
            ->assertJsonPath('data.thumbnail.media.url', 'https://example.test/catalog.png')
            ->assertJsonPath('data.images.0.media.url', 'https://example.test/gallery.png')
            ->assertJsonPath('data.variants.0.sku', $variant->sku)
            ->assertJsonPath('data.variants.0.price', static fn ($price) => is_numeric($price) && (float) $price === 12345.0);
    }

    private function attachThumbnail(Product $product): void
    {
        $media = Media::create([
            'disk' => 'public',
            'path' => 'catalog.png',
            'url' => 'https://example.test/catalog.png',
            'mime_type' => 'image/png',
            'size_bytes' => 128,
        ]);

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
            'is_thumbnail' => true,
            'sort_order' => 1,
        ])->assertCreated();
    }

    private function attachGalleryImage(Product $product): void
    {
        $media = Media::create([
            'disk' => 'public',
            'path' => 'gallery.png',
            'url' => 'https://example.test/gallery.png',
            'mime_type' => 'image/png',
            'size_bytes' => 256,
        ]);

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
            'is_thumbnail' => false,
            'sort_order' => 0,
        ])->assertCreated();
    }
}
