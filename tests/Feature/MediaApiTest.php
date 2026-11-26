<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SitePage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TenantApiTestCase;

class MediaApiTest extends TenantApiTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.r2.bucket' => 'datn-bucket']);
        Storage::fake('r2');
    }

    public function test_upload_stores_media_on_r2_with_the_tenant_prefix(): void
    {
        [$tenant] = $this->actingAsTenantRole('staff');

        $media = $this->upload();

        $this->assertSame('r2', $media->disk);
        $this->assertStringStartsWith('tenants/'.$tenant->id.'/media/', $media->path);
        $this->assertSame('image/png', $media->mime_type);
        Storage::disk('r2')->assertExists($media->path);

        $this->getJson($this->adminUrl('admin/media'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $media->id);
    }

    public function test_media_index_supports_search_and_page_size(): void
    {
        $this->actingAsTenantRole('owner');

        foreach (['Banner chính', 'Banner phụ', 'Logo'] as $alt) {
            Media::create([
                'disk' => 'r2',
                'path' => 'tenants/1/media/'.$alt.'.png',
                'url' => 'https://cdn.test/'.$alt.'.png',
                'mime_type' => 'image/png',
                'size_bytes' => 1,
                'alt_text' => $alt,
            ]);
        }

        $this->getJson($this->adminUrl('admin/media?search=banner&per_page=1'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_media_can_be_assigned_as_a_product_thumbnail(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao', 'base_price' => 1000]);

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
            'is_thumbnail' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('product_images', [
            'product_id' => $product->id,
            'media_id' => $media->id,
            'is_thumbnail' => true,
        ]);

        $this->getJson($this->adminUrl('admin/products/'.$product->id))
            ->assertOk()
            ->assertJsonPath('data.thumbnail.media.url', $media->url);
    }

    public function test_product_gallery_supports_multiple_images_and_thumbnail_switch(): void
    {
        $this->actingAsTenantRole('owner');
        $first = $this->upload();
        $second = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao', 'base_price' => 1000]);

        $firstImage = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $first->id,
            'is_thumbnail' => true,
            'sort_order' => 0,
        ])->assertCreated()->json('data');

        $secondImage = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $second->id,
            'sort_order' => 1,
        ])->assertCreated()->json('data');

        $this->getJson($this->adminUrl('admin/products/'.$product->id))
            ->assertOk()
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.thumbnail.media.url', $first->url);

        $this->patchJson($this->adminUrl('admin/products/'.$product->id.'/images/'.$secondImage['id']), [
            'is_thumbnail' => true,
        ])->assertOk();

        $this->getJson($this->adminUrl('admin/products/'.$product->id))
            ->assertJsonPath('data.thumbnail.media.url', $second->url);
        $this->assertDatabaseHas('product_images', ['id' => $firstImage['id'], 'is_thumbnail' => false]);

        $this->deleteJson($this->adminUrl('admin/products/'.$product->id.'/images/'.$secondImage['id']))
            ->assertOk();

        $this->assertDatabaseMissing('product_images', ['id' => $secondImage['id']]);
        $this->getJson($this->adminUrl('admin/products/'.$product->id))
            ->assertJsonPath('data.thumbnail.media.url', $first->url);
    }

    public function test_admin_can_update_and_delete_media(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();

        $this->putJson($this->adminUrl('admin/media/'.$media->id), ['alt_text' => 'Tên mới'])
            ->assertOk()
            ->assertJsonPath('data.alt_text', 'Tên mới');

        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))->assertOk();

        $this->assertDatabaseMissing('media', ['id' => $media->id]);
        Storage::disk('r2')->assertMissing($media->path);
    }

    public function test_delete_is_blocked_while_media_is_referenced(): void
    {
        $this->actingAsTenantRole('owner');
        $productMedia = $this->upload();
        $pageMedia = $this->upload();

        $product = Product::create(['name' => 'Áo', 'slug' => 'ao', 'base_price' => 1000]);
        ProductImage::create([
            'product_id' => $product->id,
            'media_id' => $productMedia->id,
            'is_thumbnail' => true,
        ]);
        SitePage::create([
            'slug' => 'about',
            'title' => 'Giới thiệu',
            'page_type' => 'content',
            'draft_data' => [
                'content' => [['type' => 'ImageSection', 'props' => ['mediaId' => $pageMedia->id]]],
                'root' => ['props' => []],
            ],
        ]);

        $this->deleteJson($this->adminUrl('admin/media/'.$productMedia->id))->assertStatus(422);
        $this->deleteJson($this->adminUrl('admin/media/'.$pageMedia->id))->assertStatus(422);

        $this->assertDatabaseHas('media', ['id' => $productMedia->id]);
        $this->assertDatabaseHas('media', ['id' => $pageMedia->id]);
    }

    private function upload(): Media
    {
        $response = $this->post($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->createWithContent('pixel.png', base64_decode(self::PNG)),
            'alt_text' => 'Ảnh test',
        ], ['Accept' => 'application/json']);

        $response->assertCreated();

        return Media::findOrFail($response->json('data.id'));
    }
}
