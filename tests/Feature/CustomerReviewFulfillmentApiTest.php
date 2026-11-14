<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Fulfillment;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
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

        $this->getJson($this->tenantUrl($domain, 'admin/customers'))
            ->assertOk()->assertJsonFragment(['name' => 'Loyal Customer']);

        $this->postJson($this->tenantUrl($domain, 'admin/customers/'.$customer->id.'/loyalty-points'), [
            'points' => 3,
            'type' => 'add',
        ])->assertOk()->assertJsonPath('data.loyalty_points', 8);

        $this->postJson($this->tenantUrl($domain, 'admin/customers/'.$customer->id.'/loyalty-points'), [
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

        $this->getJson($this->tenantUrl($domain, 'admin/reviews'))
            ->assertOk()->assertJsonFragment(['comment' => 'Good product']);
        $this->putJson($this->tenantUrl($domain, 'admin/reviews/'.$review->id.'/status'), [
            'status' => 'approved',
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'products/'.$product->slug.'/reviews'))
            ->assertOk()
            ->assertJsonPath('total_reviews', 1)
            ->assertJsonPath('average_rating', 5);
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

        $this->putJson($this->tenantUrl($domain, 'admin/fulfillments/'.$fulfillment->id.'/status'), [
            'status' => 'shipped',
            'tracking_number' => 'TRACK-123',
            'shipping_provider' => 'GHN',
        ])->assertOk()
            ->assertJsonPath('status', 'shipped')
            ->assertJsonPath('tracking_number', 'TRACK-123');
    }
}
