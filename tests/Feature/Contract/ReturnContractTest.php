<?php

namespace Tests\Feature\Contract;

use App\Models\Location;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class ReturnContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const RETURN_KEYS = [
        'id',
        'order_id',
        'reason',
        'status',
        'image_media_ids',
        'images',
        'created_at',
        'updated_at',
    ];

    public function test_index_returns_a_paginated_envelope(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder();
        OrderReturn::create(['order_id' => $order->id, 'reason' => 'Hỏng', 'status' => 'pending']);

        $response = $this->getJson($this->adminUrl('admin/returns'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $this->assertJsonListKeys($response, [...self::RETURN_KEYS, 'order']);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_process_return_returns_the_return_inside_data(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder();

        $response = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Sản phẩm lỗi',
        ])->assertCreated();

        $response->assertJsonPath('message', 'Return processed successfully');
        $this->assertJsonKeys($response, self::RETURN_KEYS);
        $response->assertJsonPath('data.status', 'pending');
        $response->assertJsonPath('data.images', []);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'fulfillment_status' => 'returned',
        ]);
    }

    public function test_return_images_are_resolved_from_media_ids(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder();
        $media = Media::create([
            'disk' => 'r2',
            'path' => 'tenants/1/returns/photo.webp',
            'url' => 'https://cdn.test/return.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 10,
            'alt_text' => 'Minh chứng',
        ]);

        $response = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Trầy xước',
            'image_media_ids' => [$media->id],
        ])->assertCreated();

        $response->assertJsonPath('data.image_media_ids', [$media->id]);
        $response->assertJsonPath('data.images.0.id', $media->id);
        $response->assertJsonPath('data.images.0.url', 'https://cdn.test/return.webp');
        $response->assertJsonPath('data.images.0.alt_text', 'Minh chứng');

        $this->getJson($this->adminUrl('admin/orders/'.$order->id))
            ->assertOk()
            ->assertJsonPath('data.returns.0.images.0.url', 'https://cdn.test/return.webp');

        $this->deleteJson($this->adminUrl('admin/media/'.$media->id))->assertStatus(422);
    }

    public function test_restock_returns_success_and_is_single_use(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variant, $location] = $this->makeOrderWithVariant(stock: 0, quantity: 1);
        $returnId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hoàn',
        ])->json('data.id');

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertOk()
            ->assertJsonPath('message', 'Return restocked successfully')
            ->assertJsonPath('data.status', 'restocked');

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertStatus(400)
            ->assertJsonPath('error', 'Return is already restocked.');

        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 1,
        ]);
    }

    public function test_restocked_return_on_create_restores_inventory_to_default_location(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variant, $location] = $this->makeOrderWithVariant(stock: 2, quantity: 2);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Customer returned item',
            'status' => 'restocked',
        ])->assertCreated()->assertJsonPath('data.status', 'restocked');

        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 2,
            'available' => 2,
        ]);
    }

    public function test_process_return_keeps_the_error_key_on_failure(): void
    {
        $this->actingAsTenantRole('owner');

        $this->postJson($this->adminUrl('admin/orders/999999/returns'), [
            'reason' => 'Không tồn tại',
        ])->assertStatus(400)->assertJsonStructure(['error']);
    }

    public function test_reason_is_required_and_status_is_constrained(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->makeOrder();

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'x',
            'status' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    private function makeOrder(): Order
    {
        return Order::create([
            'order_number' => 'ORD-RET-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách trả hàng',
            'customer_phone' => '0900000002',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
    }

    /**
     * @return array{0: Order, 1: ProductVariant, 2: Location}
     */
    private function makeOrderWithVariant(int $stock, int $quantity): array
    {
        $location = Location::create([
            'name' => 'Kho mặc định',
            'code' => 'DEF-'.uniqid(),
            'is_default' => true,
        ]);

        $product = Product::create([
            'name' => 'Return item '.uniqid(),
            'slug' => 'return-item-'.uniqid(),
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'RET-'.uniqid(),
            'price' => 100,
            'stock_quantity' => $stock,
        ]);

        $order = $this->makeOrder();
        OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'product_name' => 'Return item',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => $quantity,
            'total' => 100 * $quantity,
        ]);

        return [$order, $variant, $location];
    }
}
