<?php

namespace Tests\Feature\Contract;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Review;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class ReviewContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const REVIEW_KEYS = [
        'id',
        'tenant_id',
        'product_id',
        'customer_id',
        'rating',
        'comment',
        'status',
        'created_at',
        'updated_at',
        'customer',
        'images',
    ];

    public function test_storefront_index_paginates_and_reports_aggregates_in_meta(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $this->makeReview($product, 'approved', 4, $tenant->id);

        $response = $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'average_rating', 'total_reviews']);
        $this->assertJsonListKeys($response, self::REVIEW_KEYS);
        $response->assertJsonPath('meta.total_reviews', 1);
        $response->assertJsonPath('meta.average_rating', 4);
    }

    public function test_storefront_index_hides_unapproved_reviews(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $this->makeReview($product, 'pending', 5, $tenant->id);

        $response = $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))->assertOk();

        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.total_reviews', 0);
    }

    public function test_storefront_customer_block_only_contains_the_loaded_columns(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $this->makeReview($product, 'approved', 5, $tenant->id);

        $customer = $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))
            ->json('data.0.customer');

        $this->assertSame(['id', 'name'], array_keys($customer));
    }

    public function test_admin_index_filters_by_status_and_keeps_the_review_shape(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $this->makeReview($product, 'pending', 3, $tenant->id);
        $this->makeReview($product, 'approved', 5, $tenant->id);

        $all = $this->getJson($this->adminUrl('admin/reviews'))->assertOk();
        $this->assertEnvelope($all, ['current_page', 'last_page', 'per_page', 'total']);
        $all->assertJsonPath('meta.total', 2);

        $pending = $this->getJson($this->adminUrl('admin/reviews?status=pending'))->assertOk();
        $pending->assertJsonPath('meta.total', 1);
        $pending->assertJsonPath('data.0.status', 'pending');
    }

    public function test_admin_index_includes_the_product_block(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $this->makeReview($product, 'pending', 5, $tenant->id);

        $row = $this->getJson($this->adminUrl('admin/reviews'))->assertOk()->json('data.0');

        $this->assertContains('product', array_keys($row));
        $this->assertSame(['id', 'name'], array_keys($row['product']));
    }

    public function test_update_status_returns_the_review_inside_data(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $review = $this->makeReview($product, 'pending', 5, $tenant->id);

        $response = $this->putJson($this->adminUrl("admin/reviews/{$review->id}/status"), [
            'status' => 'approved',
        ])->assertOk();

        $response->assertJsonPath('message', 'Review status updated successfully');
        $response->assertJsonPath('data.status', 'approved');
        $this->assertJsonKeys($response, [
            'id', 'tenant_id', 'product_id', 'customer_id', 'rating',
            'comment', 'status', 'created_at', 'updated_at',
        ]);

        $this->getJson($this->adminUrl('admin/reviews'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $review->id)
            ->assertJsonPath('data.0.comment', 'Good product')
            ->assertJsonPath('data.0.status', 'approved');

        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))
            ->assertOk()
            ->assertJsonPath('meta.total_reviews', 1)
            ->assertJsonPath('meta.average_rating', 5)
            ->assertJsonPath('data.0.id', $review->id)
            ->assertJsonPath('data.0.comment', 'Good product');
    }

    public function test_status_must_be_one_of_the_allowed_values(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $product = $this->makeProduct();
        $review = $this->makeReview($product, 'pending', 5, $tenant->id);

        $this->putJson($this->adminUrl("admin/reviews/{$review->id}/status"), [
            'status' => 'whatever',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    private function makeProduct(): Product
    {
        return Product::create([
            'name' => 'Review target '.uniqid(),
            'slug' => 'review-'.uniqid(),
        ]);
    }

    private function makeReview(Product $product, string $status, int $rating, string $tenantId): Review
    {
        $customer = Customer::create([
            'name' => 'Reviewer',
            'email' => 'reviewer-'.uniqid().'@example.test',
            'phone' => '0900000001',
        ]);

        return Review::create([
            'tenant_id' => $tenantId,
            'product_id' => $product->id,
            'customer_id' => $customer->id,
            'rating' => $rating,
            'comment' => 'Good product',
            'status' => $status,
        ]);
    }
}
