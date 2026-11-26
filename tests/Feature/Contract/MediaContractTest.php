<?php

namespace Tests\Feature\Contract;

use App\Models\Media;
use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class MediaContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const MEDIA_KEYS = [
        'id',
        'disk',
        'path',
        'url',
        'mime_type',
        'size_bytes',
        'alt_text',
        'created_at',
        'updated_at',
    ];

    private const PRODUCT_IMAGE_KEYS = [
        'id',
        'product_id',
        'variant_id',
        'media_id',
        'is_thumbnail',
        'sort_order',
        'created_at',
        'updated_at',
        'media',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('r2');
        config(['filesystems.disks.r2.bucket' => 'datn-bucket']);
    }

    public function test_index_returns_a_paginated_envelope(): void
    {
        $this->actingAsTenantRole('owner');
        $this->upload();

        $response = $this->getJson($this->adminUrl('admin/media'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, self::MEDIA_KEYS);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_store_returns_the_media_inside_data(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->uploadResponse();

        $response->assertCreated()->assertJsonPath('message', 'Tải lên media thành công');
        $this->assertJsonKeys($response, self::MEDIA_KEYS);
        // disk/alt_text do request quyết định, kiểu phải giữ nguyên.
        $response->assertJsonPath('data.disk', 'r2');
        $response->assertJsonPath('data.alt_text', 'Ảnh test');
    }

    public function test_update_returns_the_media_inside_data(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();

        $response = $this->putJson($this->adminUrl('admin/media/'.$media->id), [
            'alt_text' => 'Tên mới',
        ])->assertOk();

        $response->assertJsonPath('message', 'Cập nhật media thành công');
        $response->assertJsonPath('data.alt_text', 'Tên mới');
        $this->assertJsonKeys($response, self::MEDIA_KEYS);
    }

    public function test_assign_to_product_returns_the_product_image_inside_data(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao', 'base_price' => 1000]);

        $response = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
            'is_thumbnail' => true,
        ])->assertCreated();

        $response->assertJsonPath('message', 'Gán ảnh cho sản phẩm thành công');
        $this->assertJsonKeys($response, self::PRODUCT_IMAGE_KEYS);
        $response->assertJsonPath('data.is_thumbnail', true);
        $response->assertJsonPath('data.media.id', $media->id);
    }

    public function test_update_product_image_returns_the_product_image_inside_data(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao-b', 'base_price' => 1000]);

        $imageId = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
        ])->json('data.id');

        $response = $this->patchJson($this->adminUrl('admin/products/'.$product->id.'/images/'.$imageId), [
            'is_thumbnail' => true,
        ])->assertOk();

        $response->assertJsonPath('data.is_thumbnail', true);
        $this->assertJsonKeys($response, self::PRODUCT_IMAGE_KEYS);
    }

    public function test_sort_order_is_min_zero_only_on_update(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao-c', 'base_price' => 1000]);

        // assignToProduct: `nullable|integer`, nên số âm vẫn qua.
        $imageId = $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
            'sort_order' => -5,
        ])->assertCreated()->json('data.id');

        // updateProductImage: `sometimes|integer|min:0`, nên số âm bị từ chối.
        $this->patchJson($this->adminUrl('admin/products/'.$product->id.'/images/'.$imageId), [
            'sort_order' => -1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['sort_order']);
    }

    public function test_destroy_endpoints_keep_the_message_only_body(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();

        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Đã xóa media']);
    }

    public function test_referenced_media_cannot_be_deleted(): void
    {
        $this->actingAsTenantRole('owner');
        $media = $this->upload();
        $product = Product::create(['name' => 'Áo', 'slug' => 'ao-d', 'base_price' => 1000]);

        $this->postJson($this->adminUrl('admin/products/'.$product->id.'/images'), [
            'media_id' => $media->id,
        ])->assertCreated();

        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ảnh đang được dùng cho sản phẩm, không thể xóa.');
    }

    public function test_upload_rejects_an_unsupported_extension(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->create('notes.txt', 1),
        ])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    }

    private function upload(): Media
    {
        return Media::findOrFail($this->uploadResponse()->json('data.id'));
    }

    private function uploadResponse(): TestResponse
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        return $this->post($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->createWithContent('photo.png', $png),
            'alt_text' => 'Ảnh test',
        ], ['Accept' => 'application/json']);
    }
}
