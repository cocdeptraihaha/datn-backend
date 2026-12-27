<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Tenant;
use App\Models\UserTenant;
use App\Tenancy\DatabaseTenancyBootstrapper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TenantApiTestCase;

class MerchantStoreBrandTest extends TenantApiTestCase
{
    public function test_owner_can_set_a_logo_and_rename_without_changing_the_shop_identity(): void
    {
        [$shop, , $domain] = $this->actingAsTenantRole('owner');
        $media = $this->image();
        $path = $this->adminUrl('auth/stores/'.$shop->id);
        $this->patchJson($path, ['name' => 'Nếp mới', 'logo_media_id' => $media->id, 'logo_url' => 'https://unused.example/test'])
            ->assertOk()->assertJsonPath('data.name', 'Nếp mới')->assertJsonPath('data.logo_url', $media->url)
            ->assertJsonPath('data.id', $shop->id)->assertJsonPath('data.domain', $domain);
        $this->getJson($this->tenantUrl($domain, 'shop-info'))->assertOk()
            ->assertJsonPath('data.name', 'Nếp mới')->assertJsonPath('data.logo_url', $media->url);
        $this->patchJson($path, ['name' => 'Tên sau'])->assertOk()->assertJsonPath('data.logo_media_id', $media->id);
        $delete = $this->adminUrl('admin/media/'.$media->id);
        $this->deleteJson($delete)->assertUnprocessable();
        $this->patchJson($path, ['name' => 'Tên sau', 'logo_media_id' => null])->assertOk()->assertJsonPath('data.logo_url', null);
        Storage::fake('public');
        $this->deleteJson($delete)->assertOk();
        $this->assertNull(Media::find($media->id));
    }

    public function test_staff_cannot_edit_brand_and_owner_cannot_edit_another_owners_store(): void
    {
        [$other] = $this->actingAsTenantRole('owner');
        $this->actingAsTenantRole('owner');
        $this->patchJson($this->adminUrl('auth/stores/'.$other->id), ['name' => 'Sai cửa hàng'])->assertNotFound();
        $this->assertNotSame('Sai cửa hàng', Tenant::findOrFail($other->id)->store_name);
        [$staffShop] = $this->actingAsTenantRole('staff');
        $this->patchJson($this->adminUrl('auth/stores/'.$staffShop->id), ['name' => 'Không được đổi'])->assertNotFound();
    }

    public function test_invalid_image_or_name_leaves_previous_brand_unchanged(): void
    {
        [$shop] = $this->actingAsTenantRole('owner');
        $good = $this->image();
        $path = $this->adminUrl('auth/stores/'.$shop->id);
        $this->patchJson($path, ['name' => 'Ban đầu', 'logo_media_id' => $good->id])->assertOk();
        foreach ([999999, $this->image('video/mp4')->id, $this->image('image/svg+xml')->id, $this->image('image/png', 'local')->id] as $invalid) {
            $this->patchJson($path, ['name' => 'Không lưu', 'logo_media_id' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('logo_media_id');
        }
        $this->patchJson($path, ['name' => ' ', 'logo_media_id' => null])->assertUnprocessable();
        $this->assertSame('Ban đầu', $shop->fresh()->store_name);
        $this->assertSame($good->id, $shop->fresh()->logo_media_id);
    }

    public function test_same_media_id_is_resolved_only_in_target_shops_real_database(): void
    {
        [$a] = $this->actingAsTenantRole('owner');
        [$b, $owner] = $this->actingAsTenantRole('owner');
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $a->id, 'role' => 'owner']);
        config(['tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class]]);
        $paths = [];
        try {
            foreach ([$a, $b] as $shop) {
                $file = tempnam(database_path(), 'brand-test-');
                $paths[] = $file;
                $shop->setInternal('db_name', basename($file));
                $shop->save();
                $shop->run(function () use ($shop) {
                    Schema::create('media', function (Blueprint $table) {
                        $table->id();
                        $table->string('disk');
                        $table->string('mime_type');
                        $table->string('url');
                        $table->timestamps();
                    });
                    Media::create(['disk' => 'public', 'mime_type' => 'image/png', 'url' => '/logo-'.$shop->id.'.png']);
                });
            }
            // Active shop B and edited row A both have media #1.
            $this->withHeader('X-Tenant-Id', $b->id)
                ->patchJson($this->adminUrl('auth/stores/'.$a->id), ['name' => 'Shop A', 'logo_media_id' => 1])
                ->assertOk()->assertJsonPath('data.logo_url', '/logo-'.$a->id.'.png');
            $this->assertNull($b->fresh()->logo_url);
            $this->assertFalse(tenancy()->initialized);
        } finally {
            tenancy()->end();
            foreach ($paths as $file) {
                unlink($file);
            }
        }
    }

    private function image(string $mime = 'image/png', string $disk = 'public'): Media
    {
        $path = 'media/'.uniqid().'.png';

        return Media::create([
            'disk' => $disk, 'path' => $path, 'url' => 'https://images.example/'.$path,
            'mime_type' => $mime, 'size_bytes' => 128,
        ]);
    }
}
