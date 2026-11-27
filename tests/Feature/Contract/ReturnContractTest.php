<?php

namespace Tests\Feature\Contract;

use App\Models\Location;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderReturn;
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
        // index eager-load `order`, nên item có thêm key đó.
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
        // processReturn không load `order`, nên payload không có key đó.
        $this->assertJsonKeys($response, self::RETURN_KEYS);
        $response->assertJsonPath('data.status', 'pending');
        // `images` là accessor append: mảng rỗng vẫn phải hiện diện.
        $response->assertJsonPath('data.images', []);

        // Side effect trên đơn hàng: mất contract này nếu không assert.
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
    }

    public function test_restock_returns_success_and_is_single_use(): void
    {
        $this->actingAsTenantRole('owner');
        Location::create(['name' => 'Kho mặc định', 'code' => 'DEF-1', 'is_default' => true]);
        $order = $this->makeOrder();
        $returnId = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hoàn',
        ])->json('data.id');

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertOk()
            ->assertJsonPath('message', 'Return restocked successfully')
            ->assertJsonPath('data.status', 'restocked');

        // Lần 2: giữ nguyên key `error` + 400 của bản gốc.
        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertStatus(400)
            ->assertJsonPath('error', 'Return is already restocked.');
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
}
