<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Fulfillment;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class CustomerReviewFulfillmentApiTest extends TenantApiTestCase
{
    public function test_customer_list_and_loyalty_points_follow_merchant_permissions(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $customer = Customer::create([
            'name' => 'Loyal Customer',
            'email' => 'loyal@example.test',
            'phone' => '0900000001',
            'loyalty_points' => 5,
        ]);

        $this->getJson($this->adminUrl('admin/customers'))
            ->assertOk()->assertJsonFragment(['name' => 'Loyal Customer']);

        $this->postJson($this->adminUrl('admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 3,
            'type' => 'add',
        ])->assertOk()->assertJsonPath('data.loyalty_points', 8);

        $this->postJson($this->adminUrl('admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 20,
            'type' => 'subtract',
        ])->assertOk()->assertJsonPath('data.loyalty_points', 0);
    }

    public function test_review_moderation_exposes_approved_reviews_to_storefront(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = Product::create(['name' => 'Review target', 'slug' => 'review-target']);
        $customer = Customer::create([
            'name' => 'Reviewer',
            'email' => 'reviewer@example.test',
            'phone' => '0900000002',
        ]);
        $review = Review::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'customer_id' => $customer->id,
            'rating' => 5,
            'comment' => 'Good product',
            'status' => 'pending',
        ]);

        $this->getJson($this->adminUrl('admin/reviews'))
            ->assertOk()->assertJsonFragment(['comment' => 'Good product']);
        $this->putJson($this->adminUrl('admin/reviews/'.$review->id.'/status'), [
            'status' => 'approved',
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))
            ->assertOk()
            ->assertJsonPath('meta.total_reviews', 1)
            ->assertJsonPath('meta.average_rating', 5);
    }

    public function test_customer_review_accepts_multiple_images(): void
    {
        [$tenant, $user, $domain] = $this->actingAsTenantRole('owner');
        config(['filesystems.disks.r2.bucket' => 'datn-bucket']);
        Storage::fake('r2');

        $product = Product::create(['name' => 'Review target', 'slug' => 'review-target']);
        $account = CustomerAccount::create([
            'name' => 'Reviewer',
            'email' => 'reviewer-images@example.test',
            'password' => 'secret-pass',
        ]);
        Customer::create([
            'customer_account_id' => $account->id,
            'name' => 'Reviewer',
            'email' => 'reviewer-images@example.test',
            'phone' => '0900000004',
        ]);
        $token = $account->createToken('review-test', ['customer', 'tenant:'.$tenant->id])->plainTextToken;

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        // Drop the merchant guard set by actingAsTenantRole so the bearer customer token is used.
        $this->app['auth']->forgetGuards();

        $response = $this->post($this->tenantUrl($domain, 'customer/products/'.$product->slug.'/reviews'), [
            'rating' => 5,
            'comment' => 'Ảnh thực tế',
            'images' => [
                UploadedFile::fake()->createWithContent('one.png', $png),
                UploadedFile::fake()->createWithContent('two.png', $png),
            ],
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertCreated()->assertJsonCount(2, 'data.images');
        $this->assertDatabaseCount('review_images', 2);

        $imageUrl = $response->json('data.images.0.media.url');
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        $this->getJson($this->adminUrl('admin/reviews'))
            ->assertOk()
            ->assertJsonPath('data.0.images.0.media.url', $imageUrl);
    }

    public function test_return_can_attach_images_and_shows_on_order(): void
    {
        $this->actingAsTenantRole('owner');

        $media = Media::create([
            'disk' => 'r2',
            'path' => 'tenants/1/returns/damaged.webp',
            'url' => 'https://cdn.test/damaged.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 1000,
            'alt_text' => 'Hàng lỗi',
        ]);
        $order = Order::create([
            'order_number' => 'ORD-RMA-IMG',
            'customer_name' => 'Recipient',
            'customer_phone' => '0900000005',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hàng bị lỗi',
            'status' => 'pending',
            'image_media_ids' => [$media->id],
        ])->assertCreated()
            ->assertJsonPath('data.images.0.url', $media->url);

        $this->getJson($this->adminUrl('admin/orders/'.$order->id))
            ->assertOk()
            ->assertJsonPath('order.returns.0.images.0.url', $media->url);

        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))->assertStatus(422);
    }

    public function test_fulfillment_update_persists_tracking_details(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $order = Order::create([
            'order_number' => 'ORD-FUL-001',
            'customer_name' => 'Recipient',
            'customer_phone' => '0900000003',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $fulfillment = Fulfillment::create(['order_id' => $order->id, 'status' => 'pending']);

        $this->putJson($this->adminUrl('admin/fulfillments/'.$fulfillment->id.'/status'), [
            'status' => 'shipped',
            'tracking_number' => 'TRACK-123',
            'shipping_provider' => 'GHN',
        ])->assertOk()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.tracking_number', 'TRACK-123');
    }
}
