<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TenantMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_tenant_admin_can_upload_media_and_assign_to_product(): void
    {
        Storage::fake('public');

        $tenantId = 'shop-' . uniqid();
        $tenant = Tenant::create(['id' => $tenantId]);
        $domain = $tenantId . '.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->artisan('tenants:migrate', ['--tenants' => [$tenantId]]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenantId,
            'role' => 'admin',
        ]);
        $token = $user->createToken('test_token')->plainTextToken;

        // 1. Upload media
        $file = UploadedFile::fake()->image('banner.jpg', 600, 600);
        $uploadResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/media", [
                'file' => $file,
                'alt_text' => 'Ảnh sản phẩm mẫu',
            ]);

        $uploadResponse->assertStatus(201);
        $mediaId = $uploadResponse->json('media.id');

        // 2. Create product inside tenant and assign media
        $productId = null;
        $tenant->run(function () use (&$productId) {
            $product = Product::create([
                'name' => 'Áo Phông Cao Cấp',
                'slug' => 'ao-phong-cao-cap',
                'base_price' => 250000,
            ]);
            $productId = $product->id;
        });

        $assignResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("http://{$domain}/api/admin/products/{$productId}/images", [
                'media_id' => $mediaId,
                'is_thumbnail' => true,
            ]);

        $assignResponse->assertStatus(201);
        $assignResponse->assertJsonPath('product_image.is_thumbnail', true);

        $tenant->delete();
    }
}
