<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class CustomerReviewFulfillmentApiTest extends TenantApiTestCase
{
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
}
