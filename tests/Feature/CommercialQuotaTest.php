<?php

namespace Tests\Feature;

use App\Mail\StaffInvitationMail;
use App\Models\Media;
use App\Models\Product;
use App\Models\Review;
use App\Models\StaffInvitation;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\UserTenant;
use App\Services\Platform\QuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TenantApiTestCase;

class CommercialQuotaTest extends TenantApiTestCase
{
    private const MB = 1048576;

    public function test_product_limit_zero_unlimited_and_downgrade_preserve_edit_delete(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_products' => 1]);
        $productId = $this->postJson($this->adminUrl('admin/products'), $this->product('First'))
            ->assertCreated()->json('data.id');
        $this->postJson($this->adminUrl('admin/products'), $this->product('Second'))
            ->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->assertSame(1, Product::count());

        $this->limits($tenant, ['max_products' => 0]);
        $report = app(QuotaService::class)->report($tenant, false);
        $this->assertSame(1, $report['usage']['products']);
        $this->assertContains('products', $report['exceeded']);
        $this->assertSame(0, $report['remaining']['products']);
        $this->getJson($this->adminUrl('admin/products/'.$productId))->assertOk();
        $this->putJson($this->adminUrl('admin/products/'.$productId), ['name' => 'Updated'])->assertOk();
        $this->postJson($this->adminUrl('admin/products/'.$productId.'/variants'), [
            'sku' => 'SAME-PRODUCT', 'price' => 100000,
        ])->assertCreated();
        $this->assertSame(1, Product::count());
        $this->deleteJson($this->adminUrl('admin/products/'.$productId))->assertOk();

        $this->postJson($this->adminUrl('admin/products'), $this->product('Zero'))
            ->assertUnprocessable()->assertJsonValidationErrors('products');

        // Explicit unlimited must win over an old alias on an active plan.
        $this->limits($tenant, ['max_products' => null, 'products' => 0]);
        $this->postJson($this->adminUrl('admin/products'), $this->product('Unlimited'))->assertCreated();
        $this->postJson($this->adminUrl('admin/products'), $this->product('Another'))->assertCreated();
        $this->assertNull(app(QuotaService::class)->limitsForTenant($tenant)['products']);
    }

    public function test_expired_plan_blocks_products_and_new_variants_but_existing_data_can_be_edited(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $product = $this->postJson($this->adminUrl('admin/products'), $this->product('Existing') + [
            'variants' => [['sku' => 'EXISTING-VARIANT', 'price' => 100000]],
        ])->assertCreated()->json('data');
        $productId = $product['id'];
        $variantId = $product['variants'][0]['id'];

        $this->subscription($tenant)->update(['ends_at' => now()->subSecond()]);
        $this->postJson($this->adminUrl('admin/products'), $this->product('Denied'))
            ->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->postJson($this->adminUrl('admin/products/'.$productId.'/variants'), [
            'sku' => 'QUOTA-NEW', 'price' => 100000,
        ])->assertUnprocessable()->assertJsonPath('code', 'subscription_required');
        $this->putJson($this->adminUrl('admin/products/'.$productId), [
            'name' => 'Must not partially save',
            'variants' => [
                ['id' => $variantId, 'sku' => 'EXISTING-VARIANT', 'price' => 100000],
                ['sku' => 'NESTED-NEW', 'price' => 200000],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertSame('Existing', Product::findOrFail($productId)->name);
        $this->assertSame(1, Product::findOrFail($productId)->variants()->count());
        $this->putJson($this->adminUrl('admin/products/'.$productId.'/variants/'.$variantId), ['price' => 110000])->assertOk();

        $this->getJson($this->adminUrl('admin/products/'.$productId))->assertOk();
        $this->putJson($this->adminUrl('admin/products/'.$productId), ['name' => 'Still editable'])->assertOk();
        $this->assertSame('Still editable', Product::findOrFail($productId)->name);
        $this->deleteJson($this->adminUrl('admin/products/'.$productId))->assertOk();
        $report = app(QuotaService::class)->report($tenant, false);
        $this->assertFalse($report['active']);
        $this->assertSame(0, $report['limits']['products']);
        $this->assertSame(0, $report['limits']['staff']);
        $this->assertSame(0, $report['limits']['storage_mb']);
    }

    public function test_media_quota_compares_exact_total_bytes_and_keeps_deletions(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_storage_mb' => 1]);
        config(['filesystems.disks.r2.bucket' => null]);
        Storage::fake('public');

        $png = $this->png();
        $this->storedMedia(self::MB - 2 * strlen($png));
        for ($i = 1; $i <= 2; $i++) {
            $this->post($this->adminUrl('admin/media'), ['file' => UploadedFile::fake()->createWithContent("media-{$i}.png", $png)], ['Accept' => 'application/json'])
                ->assertCreated();
        }

        $this->assertSame(self::MB, (int) Media::sum('size_bytes'));
        $report = app(QuotaService::class)->report($tenant, false);
        $this->assertSame(self::MB, $report['storage_bytes']);
        $this->assertSame(self::MB, $report['storage_limit_bytes']);
        $this->assertSame(0, $report['storage_remaining_bytes']);
        $this->assertSame(1, $report['usage']['storage_mb']);
        $this->assertNull($report['usage']['database_mb']);
        $this->assertSame('unavailable', $report['sources']['database_mb']);

        $this->post($this->adminUrl('admin/media'), ['file' => UploadedFile::fake()->createWithContent('over.png', $png)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('storage_mb');
        $this->assertCount(2, Storage::disk('public')->allFiles());
        $this->assertSame(3, Media::count());

        $this->limits($tenant, ['max_storage_mb' => 0]);
        $media = Media::latest('id')->firstOrFail();
        $this->putJson($this->adminUrl('admin/media/'.$media->id), ['alt_text' => 'Still editable'])->assertOk();
        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))->assertOk();
        $this->assertSame(2, Media::count());
    }

    public function test_review_images_and_merchant_media_share_one_atomic_storage_quota(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_storage_mb' => 1]);
        config(['filesystems.disks.r2.bucket' => null]);
        Storage::fake('public');
        $png = $this->png();
        $this->storedMedia(self::MB - 2 * strlen($png));
        $this->post($this->adminUrl('admin/media'), ['file' => UploadedFile::fake()->createWithContent('merchant.png', $png)], ['Accept' => 'application/json'])
            ->assertCreated();

        $product = Product::create(['name' => 'Review product', 'slug' => 'quota-review']);
        [$account] = $this->createCustomerAccountFixture('quota-review@example.test');
        $token = $account->createToken('quota-review', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $url = $this->tenantUrl($domain, 'customer/products/'.$product->slug.'/reviews');
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $this->post($url, ['rating' => 5, 'images' => [
            UploadedFile::fake()->createWithContent('one.png', $png),
            UploadedFile::fake()->createWithContent('two.png', $png),
        ]], $headers)->assertUnprocessable()->assertJsonValidationErrors('storage_mb');
        $this->assertSame(0, Review::count());
        $this->assertSame(2, Media::count());
        $this->assertCount(1, Storage::disk('public')->allFiles());

        $this->post($url, ['rating' => 5, 'images' => [
            UploadedFile::fake()->createWithContent('allowed.png', $png),
        ]], $headers)->assertCreated()->assertJsonCount(1, 'data.images');
        $this->assertSame(self::MB, (int) Media::sum('size_bytes'));

        // Even after expiry, a text-only review is not a new media resource.
        $this->subscription($tenant)->update(['ends_at' => now()->subSecond()]);
        $this->post($url, ['rating' => 4, 'images' => [
            UploadedFile::fake()->createWithContent('expired-review.png', $png),
        ]], $headers)->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->post($url, ['rating' => 4, 'comment' => 'Text-only'], $headers)->assertCreated();
        $this->assertSame(2, Review::count());
        $this->assertCount(2, Storage::disk('public')->allFiles());
    }

    public function test_failed_review_upload_rolls_back_all_rows_and_files(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_storage_mb' => 1]);
        config(['filesystems.disks.r2.bucket' => null]);
        Storage::fake('public');

        $product = Product::create(['name' => 'Failure fixture', 'slug' => 'quota-review-failure']);
        [$account] = $this->createCustomerAccountFixture('quota-failure@example.test');
        $token = $account->createToken('quota-failure', ['customer', 'tenant:'.$tenant->id])->plainTextToken;
        $png = $this->png();
        $creates = 0;
        Media::creating(function () use (&$creates) {
            if (++$creates === 2) {
                throw new \RuntimeException('Synthetic second-row failure');
            }
        });
        $this->app['auth']->forgetGuards();

        $this->post($this->tenantUrl($domain, 'customer/products/'.$product->slug.'/reviews'), [
            'rating' => 5,
            'images' => [
                UploadedFile::fake()->createWithContent('one.png', $png),
                UploadedFile::fake()->createWithContent('two.png', $png),
            ],
        ], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->assertStatus(500);

        $this->assertSame(0, Review::count());
        $this->assertSame(0, Media::count());
        $this->assertDatabaseCount('review_images', 0);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_staff_pending_seats_expire_and_resend_cannot_bypass_current_quota(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_staff' => 1]);
        Mail::fake();
        $this->invite('old-seat@example.test')->assertCreated();
        $old = StaffInvitation::where('email', 'old-seat@example.test')->sole();
        $quota = app(QuotaService::class);
        $this->assertSame(1, $quota->usage($tenant)['staff']);
        $this->invite('second-seat@example.test')->assertUnprocessable()->assertJsonValidationErrors('staff');

        $old->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(0, $quota->usage($tenant)['staff']);
        $this->invite('second-seat@example.test')->assertCreated();
        $second = StaffInvitation::where('email', 'second-seat@example.test')->sole();

        $this->postJson($this->adminUrl('admin/staff/invitations/'.$old->id.'/resend'))
            ->assertUnprocessable()->assertJsonValidationErrors('staff');
        $this->invite('old-seat@example.test')->assertUnprocessable()->assertJsonValidationErrors('staff');

        // A valid reservation can be resent and consumed after a downgrade:
        // no additional seat is allocated.
        $this->limits($tenant, ['max_staff' => 0]);
        $this->postJson($this->adminUrl('admin/staff/invitations/'.$second->id.'/resend'))->assertOk();
        $token = Mail::queued(StaffInvitationMail::class)->last()->token;
        $this->postJson($this->adminUrl('auth/staff-invitations/accept'), [
            'token' => $token, 'email' => 'second-seat@example.test',
            'password' => 'test-pass-123', 'password_confirmation' => 'test-pass-123',
        ])->assertOk();
        $this->assertSame(1, $quota->usage($tenant)['staff']);
        $this->assertSame(1, UserTenant::where('tenant_id', $tenant->id)->where('role', 'staff')->count());
        $this->assertNotNull($second->fresh()->accepted_at);
    }

    public function test_subscription_expiry_blocks_invitation_reuse_acceptance_and_uploads_even_when_unlimited(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        Mail::fake();
        $this->invite('reserved@example.test')->assertCreated();
        $invitation = StaffInvitation::where('email', 'reserved@example.test')->sole();
        $token = Mail::queued(StaffInvitationMail::class)->last()->token;
        $hash = $invitation->token_hash;
        $this->subscription($tenant)->update(['ends_at' => now()->subSecond()]);

        $this->invite('reserved@example.test')->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->postJson($this->adminUrl('admin/staff/invitations/'.$invitation->id.'/resend'))
            ->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertSame($hash, $invitation->fresh()->token_hash);
        $this->postJson($this->adminUrl('auth/staff-invitations/accept'), [
            'token' => $token, 'email' => 'reserved@example.test',
            'password' => 'test-pass-123', 'password_confirmation' => 'test-pass-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertNull($invitation->fresh()->accepted_at);

        config(['filesystems.disks.r2.bucket' => null]);
        Storage::fake('public');
        $this->post($this->adminUrl('admin/media'), ['file' => UploadedFile::fake()->createWithContent('expired.png', $this->png())], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_override_explicit_unlimited_reset_and_no_subscription_fail_closed(): void
    {
        [$tenant, $owner] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->limits($tenant, ['max_products' => 2, 'max_staff' => 0, 'max_storage_mb' => 1]);
        $quota = app(QuotaService::class);

        $report = $quota->setOverride($tenant, ['products' => null, 'storage_mb' => 2], $owner);
        $this->assertSame(2, $report['plan_limits']['products']);
        $this->assertArrayHasKey('products', $report['overrides']);
        $this->assertNull($report['overrides']['products']);
        $this->assertNull($report['limits']['products']);
        $this->assertSame(2 * self::MB, $report['storage_limit_bytes']);

        $report = $quota->setOverride($tenant, [], $owner, null, ['max_products', 'storage_mb']);
        $this->assertSame(2, $report['limits']['products']);
        $this->assertArrayNotHasKey('products', $report['overrides']);
        $this->assertSame(self::MB, $report['storage_limit_bytes']);

        try {
            $quota->setOverride($tenant, ['storage_mb' => 2147483648], $owner);
            $this->fail('An override must respect the same bound as a plan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('limits.storage_mb', $exception->errors());
        }
        $this->assertSame(1, $quota->limitsForTenant($tenant)['storage_mb']);
        $boundary = $quota->setOverride($tenant, ['storage_mb' => 2147483647], $owner);
        $this->assertSame(2147483647 * self::MB, $boundary['storage_limit_bytes']);

        $quota->setOverride($tenant, ['products' => null], $owner);
        $this->subscription($tenant)->delete();
        $this->assertSame(0, $quota->limitsForTenant($tenant)['products']);
        $this->postJson($this->adminUrl('admin/products'), $this->product('Blocked'))->assertUnprocessable()
            ->assertJsonValidationErrors('subscription');
    }

    public function test_failed_measurement_does_not_grant_capacity(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        // Simulate a tenant schema whose product measurement is unavailable.
        Schema::shouldReceive('hasTable')->with('products')->andReturn(false);
        $quota = app(QuotaService::class);

        try {
            $quota->assertWithin($tenant, 'products', 1);
            $this->fail('Unknown usage must not be treated as zero.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }
    }

    private function subscription(Tenant $tenant): Subscription
    {
        return Subscription::where('tenant_id', $tenant->id)->orderByDesc('id')->firstOrFail();
    }

    private function limits(Tenant $tenant, array $limits): void
    {
        $this->subscription($tenant)->plan->update(['limits' => $limits]);
    }

    private function product(string $name): array
    {
        return ['name' => $name, 'base_price' => 100000];
    }

    private function invite(string $email)
    {
        return $this->postJson($this->adminUrl('admin/staff/invitations'), [
            'name' => 'Quota staff',
            'email' => $email,
            'groups' => ['orders'],
        ]);
    }

    private function storedMedia(int $bytes): void
    {
        Media::create([
            'disk' => 'public',
            'path' => 'existing.png',
            'url' => '/storage/existing.png',
            'mime_type' => 'image/png',
            'size_bytes' => $bytes,
        ]);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }
}
