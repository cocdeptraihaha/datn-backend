<?php

namespace Tests\Feature\Contract;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\UserTenant;
use Illuminate\Support\Str;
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

    public function test_restock_requires_existing_active_default_location_and_rolls_back_without_one(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variants, $items] = $this->makeDeliveredOrderWithoutLocation([['stock' => 0, 'quantity' => 2]]);
        [$variant] = $variants;
        [$item] = $items;

        $this->assertSame(0, Location::query()->count());
        $this->assertSame(0, InventoryLevel::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());

        $created = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hàng về chờ nhập kho',
            'status' => 'received',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.status', 'received');

        $returnId = (int) $created->json('data.id');
        $beforeReturn = OrderReturn::query()->findOrFail($returnId);
        $orderBefore = $order->fresh()->only(['status', 'fulfillment_status', 'financial_status']);

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertStatus(400)
            ->assertJsonStructure(['error']);

        $afterReturn = OrderReturn::query()->findOrFail($returnId);

        $this->assertSame('received', $afterReturn->status);
        $this->assertSame($beforeReturn->items, $afterReturn->items);
        $this->assertSame($beforeReturn->reason, $afterReturn->reason);
        $this->assertSame(1, OrderReturn::query()->where('order_id', $order->id)->count());
        $this->assertSame($orderBefore, $order->fresh()->only(['status', 'fulfillment_status', 'financial_status']));
        $this->assertSame(0, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(0, Location::query()->count());
        $this->assertSame(0, InventoryLevel::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());

        $location = Location::create([
            'name' => 'Kho mặc định',
            'code' => 'DEF-'.uniqid(),
            'is_default' => true,
            'is_active' => true,
            'is_fulfillment' => true,
        ]);

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertOk()
            ->assertJsonPath('data.status', 'restocked');

        $this->assertSame('restocked', OrderReturn::query()->findOrFail($returnId)->status);
        $this->assertSame(1, Location::query()->count());
        $this->assertSame(1, InventoryLevel::query()->count());
        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'on_hand' => 1,
            'available' => 1,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'location_id' => $location->id,
            'variant_id' => $variant->id,
            'quantity_delta' => 1,
            'action_type' => 'return_restock',
        ]);
        $this->assertSame(1, (int) $variant->fresh()->stock_quantity);
    }

    public function test_inactive_default_and_active_nondefault_locations_do_not_substitute_for_restock(): void
    {
        $this->actingAsTenantRole('owner');

        $inactiveDefault = Location::create([
            'name' => 'Kho mặc định ngừng dùng',
            'code' => 'INACTIVE-'.uniqid(),
            'is_default' => true,
            'is_active' => false,
            'is_fulfillment' => true,
        ]);
        $activeNonDefault = Location::create([
            'name' => 'Kho phụ đang hoạt động',
            'code' => 'SECONDARY-'.uniqid(),
            'is_default' => false,
            'is_active' => true,
            'is_fulfillment' => true,
        ]);

        [$order, $variants, $items] = $this->makeDeliveredOrderWithoutLocation([['stock' => 0, 'quantity' => 2]]);
        [$variant] = $variants;
        [$item] = $items;

        $created = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hàng về chờ nhập kho',
            'status' => 'received',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $returnId = (int) $created->json('data.id');

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertStatus(400)
            ->assertJsonStructure(['error']);

        $this->assertSame('received', OrderReturn::query()->findOrFail($returnId)->status);
        $this->assertSame(2, Location::query()->count());
        $this->assertSame(0, Location::query()->where('is_default', true)->where('is_active', true)->count());
        $this->assertTrue($inactiveDefault->fresh()->is_default);
        $this->assertFalse($inactiveDefault->fresh()->is_active);
        $this->assertFalse($activeNonDefault->fresh()->is_default);
        $this->assertTrue($activeNonDefault->fresh()->is_active);
        $this->assertSame(0, InventoryLevel::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(0, (int) $variant->fresh()->stock_quantity);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'confirmed',
            'fulfillment_status' => 'delivered',
            'financial_status' => 'pending',
        ]);

        [$secondOrder, $secondVariants, $secondItems] = $this->makeDeliveredOrderWithoutLocation([['stock' => 0, 'quantity' => 2]]);
        [$secondVariant] = $secondVariants;
        [$secondItem] = $secondItems;

        $this->postJson($this->adminUrl('admin/orders/'.$secondOrder->id.'/returns'), [
            'reason' => 'Nhập kho ngay khi thiếu kho mặc định',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $secondItem->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(400)->assertJsonPath('code', 'default_warehouse_missing');

        $this->assertSame(0, OrderReturn::query()->where('order_id', $secondOrder->id)->count());
        $this->assertSame(0, (int) $secondVariant->fresh()->stock_quantity);
        $this->assertSame(2, Location::query()->count());
        $this->assertSame(0, InventoryLevel::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertDatabaseHas('orders', [
            'id' => $secondOrder->id,
            'status' => 'confirmed',
            'fulfillment_status' => 'delivered',
            'financial_status' => 'pending',
        ]);

        $validDefault = Location::create([
            'name' => 'Kho mặc định',
            'code' => 'DEF-'.uniqid(),
            'is_default' => true,
            'is_active' => true,
            'is_fulfillment' => true,
        ]);

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertOk()
            ->assertJsonPath('data.status', 'restocked');

        $this->assertSame(1, InventoryLevel::query()->count());
        $this->assertSame(1, InventoryMovement::query()->count());
        $this->assertDatabaseHas('inventory_levels', [
            'location_id' => $validDefault->id,
            'variant_id' => $variant->id,
            'on_hand' => 1,
            'available' => 1,
        ]);
        $this->assertDatabaseMissing('inventory_levels', ['location_id' => $activeNonDefault->id]);
        $this->assertDatabaseMissing('inventory_levels', ['location_id' => $inactiveDefault->id]);
        $this->assertDatabaseHas('inventory_movements', [
            'location_id' => $validDefault->id,
            'variant_id' => $variant->id,
            'quantity_delta' => 1,
            'action_type' => 'return_restock',
        ]);
        $this->assertSame(1, (int) $variant->fresh()->stock_quantity);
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

    /**
     * @param  array<int, array{stock:int, quantity:int}>  $lines
     * @return array{0: Order, 1: array<int, ProductVariant>, 2: array<int, OrderItem>, 3: Location}
     */
    private function makeDeliveredOrder(array $lines): array
    {
        $location = Location::query()->where('is_default', true)->where('is_active', true)->first();

        if ($location === null) {
            $location = Location::create([
                'name' => 'Kho mặc định',
                'code' => 'DEF-'.uniqid(),
                'is_default' => true,
            ]);
        }

        $order = Order::create([
            'order_number' => 'ORD-PART-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách trả hàng',
            'customer_phone' => '0900000002',
            'status' => 'confirmed',
            'financial_status' => 'pending',
            'fulfillment_status' => 'delivered',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $variants = [];
        $items = [];

        foreach ($lines as $line) {
            $product = Product::create([
                'name' => 'Return item '.uniqid(),
                'slug' => 'return-item-'.uniqid(),
            ]);

            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'RET-'.uniqid(),
                'price' => 100,
                'stock_quantity' => $line['stock'],
            ]);

            InventoryLevel::create([
                'location_id' => $location->id,
                'variant_id' => $variant->id,
                'on_hand' => $line['stock'],
                'committed' => 0,
                'available' => $line['stock'],
                'incoming' => 0,
            ]);

            $variants[] = $variant;
            $items[] = OrderItem::create([
                'order_id' => $order->id,
                'variant_id' => $variant->id,
                'product_name' => 'Return item',
                'sku' => $variant->sku,
                'price' => 100,
                'quantity' => $line['quantity'],
                'total' => 100 * $line['quantity'],
            ]);
        }

        return [$order, $variants, $items, $location];
    }

    /**
     * @param  array<int, array{stock:int, quantity:int}>  $lines
     * @return array{0: Order, 1: array<int, ProductVariant>, 2: array<int, OrderItem>}
     */
    private function makeDeliveredOrderWithoutLocation(array $lines): array
    {
        $order = Order::create([
            'order_number' => 'ORD-PART-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách trả hàng',
            'customer_phone' => '0900000002',
            'status' => 'confirmed',
            'financial_status' => 'pending',
            'fulfillment_status' => 'delivered',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $variants = [];
        $items = [];

        foreach ($lines as $line) {
            $product = Product::create([
                'name' => 'Return item '.uniqid(),
                'slug' => 'return-item-'.uniqid(),
            ]);

            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'RET-'.uniqid(),
                'price' => 100,
                'stock_quantity' => $line['stock'],
            ]);

            $variants[] = $variant;
            $items[] = OrderItem::create([
                'order_id' => $order->id,
                'variant_id' => $variant->id,
                'product_name' => 'Return item',
                'sku' => $variant->sku,
                'price' => 100,
                'quantity' => $line['quantity'],
                'total' => 100 * $line['quantity'],
            ]);
        }

        return [$order, $variants, $items];
    }

    public function test_partial_return_restock_is_idempotent_and_tracks_remaining(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variants, $items] = $this->makeDeliveredOrder([
            ['stock' => 8, 'quantity' => 10],
            ['stock' => 5, 'quantity' => 2],
        ]);
        [$variantA, $variantB] = $variants;
        [$itemA, $itemB] = $items;

        $detail = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $detail->assertJsonPath('data.items.0.returnable_quantity', 10);
        $detail->assertJsonPath('data.items.1.returnable_quantity', 2);
        $this->assertContains('return_to_inventory', $detail->json('data.allowed_actions'));

        $key1 = (string) Str::uuid();
        $payload = [
            'reason' => 'Khách trả 1 món',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 1]],
            'idempotency_key' => $key1,
        ];

        $first = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), $payload)
            ->assertCreated();
        $returnId = $first->json('data.id');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantA->id, 'on_hand' => 9, 'available' => 9]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantB->id, 'on_hand' => 5, 'available' => 5]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'confirmed',
            'fulfillment_status' => 'delivered',
            'financial_status' => 'pending',
        ]);
        $replay = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), $payload)
            ->assertCreated();
        $this->assertSame($returnId, $replay->json('data.id'));
        $this->assertSame(1, OrderReturn::where('order_id', $order->id)->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantA->id, 'on_hand' => 9]);

        $conflict = $payload;
        $conflict['items'][0]['quantity'] = 2;
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), $conflict)->assertStatus(409);
        $this->assertSame(1, OrderReturn::where('order_id', $order->id)->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantA->id, 'on_hand' => 9]);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Vượt số lượng',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 10]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);
        $this->assertSame(1, OrderReturn::where('order_id', $order->id)->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantA->id, 'on_hand' => 9]);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Trả nốt dòng A',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $itemA->id, 'quantity' => 9]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantA->id, 'on_hand' => 18]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'confirmed', 'fulfillment_status' => 'delivered']);
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Trả nốt dòng B',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $itemB->id, 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variantB->id, 'on_hand' => 7]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled', 'fulfillment_status' => 'returned']);

        $after = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $after->assertJsonPath('data.items.0.returnable_quantity', 0);
        $after->assertJsonPath('data.items.1.returnable_quantity', 0);
        $this->assertNotContains('return_to_inventory', $after->json('data.allowed_actions'));
    }

    public function test_partial_return_validates_lines_variants_delivery_and_key(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variants, $items] = $this->makeDeliveredOrder([['stock' => 3, 'quantity' => 5]]);
        [$variant] = $variants;
        [$item] = $items;
        $url = $this->adminUrl('admin/orders/'.$order->id.'/returns');

        $otherOrder = $this->makeOrder();
        $otherItem = OrderItem::create([
            'order_id' => $otherOrder->id,
            'variant_id' => $variant->id,
            'product_name' => 'Other',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        $noVariantItem = OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => null,
            'product_name' => 'No variant',
            'sku' => 'NOVAR',
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);

        $base = [
            'reason' => 'Kiểm tra',
            'status' => 'restocked',
            'image_media_ids' => [],
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->postJson($url, $base + ['items' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->postJson($url, [
            'reason' => 'Kiểm tra',
            'status' => 'restocked',
            'items' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->postJson($url, [
            'reason' => 'Kiểm tra',
            'status' => 'restocked',
            'idempotency_key' => (string) Str::uuid(),
            'items' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->postJson($url, [
            'reason' => 'Kiểm tra',
            'status' => 'restocked',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $detail = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $itemsJson = collect($detail->json('data.items'))->keyBy('id');
        $this->assertSame(0, $itemsJson[$noVariantItem->id]['returnable_quantity']);
        $this->assertSame(5, $itemsJson[$item->id]['returnable_quantity']);

        $this->postJson($url, $base + ['items' => [['order_item_id' => $item->id, 'quantity' => 0]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);

        $duplicate = $this->postJson($url, $base + ['items' => [
            ['order_item_id' => $item->id, 'quantity' => 1],
            ['order_item_id' => $item->id, 'quantity' => 1],
        ]])->assertUnprocessable();
        $this->assertNotEmpty($duplicate->json('errors'));
        $this->postJson($url, $base + ['items' => [['order_item_id' => $otherItem->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_return_item');

        $this->postJson($url, $base + ['items' => [['order_item_id' => $noVariantItem->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_return_variant');

        $noKey = $base;
        unset($noKey['idempotency_key']);
        $this->postJson($url, $noKey + ['items' => [['order_item_id' => $item->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $this->postJson($url, [
            'reason' => 'Kiểm tra',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => 'not-a-uuid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $openOrder = Order::create([
            'order_number' => 'ORD-OPEN-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'open',
            'fulfillment_status' => 'unfulfilled',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $openItem = OrderItem::create([
            'order_id' => $openOrder->id,
            'variant_id' => $variant->id,
            'product_name' => 'Open',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        $this->postJson($this->adminUrl('admin/orders/'.$openOrder->id.'/returns'), $base + [
            'items' => [['order_item_id' => $openItem->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'return_requires_delivery');
        $cancelledOrder = Order::create([
            'order_number' => 'ORD-CAN-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'cancelled',
            'fulfillment_status' => 'delivered',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        $cancelledItem = OrderItem::create([
            'order_id' => $cancelledOrder->id,
            'variant_id' => $variant->id,
            'product_name' => 'Cancelled',
            'sku' => $variant->sku,
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        $this->postJson($this->adminUrl('admin/orders/'.$cancelledOrder->id.'/returns'), $base + [
            'items' => [['order_item_id' => $cancelledItem->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'return_requires_delivery');

        $this->assertSame(0, OrderReturn::whereIn('order_id', [$order->id, $openOrder->id, $cancelledOrder->id])->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 3]);
    }

    public function test_return_to_inventory_requires_both_permissions_and_delivered_state(): void
    {
        [$tenant, $user] = $this->actingAsTenantRole('owner');
        [$order, , $items] = $this->makeDeliveredOrder([['stock' => 0, 'quantity' => 5]]);
        [$item] = $items;
        $membership = UserTenant::where('user_id', $user->id)->where('tenant_id', $tenant->id)->firstOrFail();

        $membership->update(['role' => 'staff', 'permissions' => ['orders.view']]);
        $response = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertNotContains('return_to_inventory', $response->json('data.allowed_actions'));
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Không đủ quyền',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $membership->update(['permissions' => ['orders.view', 'returns.process']]);
        $response = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertNotContains('return_to_inventory', $response->json('data.allowed_actions'));
        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Tự restock khi thiếu quyền',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->assertSame(0, OrderReturn::where('order_id', $order->id)->count());
        $created = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Có quyền xử lý trả',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->postJson($this->adminUrl('admin/returns/'.$created->json('data.id').'/restock'))->assertForbidden();
        $membership->update(['permissions' => ['orders.view', 'returns.process', 'returns.restock']]);
        $response = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $this->assertContains('return_to_inventory', $response->json('data.allowed_actions'));

        $this->postJson($this->adminUrl('admin/returns/'.$created->json('data.id').'/restock'))
            ->assertOk()->assertJsonPath('data.status', 'restocked');

        $notDelivered = Order::create([
            'order_number' => 'ORD-NOTDEL-'.fake()->unique()->numerify('#####'),
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'status' => 'confirmed',
            'fulfillment_status' => 'fulfilled',
            'grand_total' => 100,
            'shipping_address' => ['city' => 'HCMC'],
        ]);
        OrderItem::create([
            'order_id' => $notDelivered->id,
            'variant_id' => $item->variant_id,
            'product_name' => 'Not delivered',
            'sku' => $item->sku,
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        $response = $this->getJson($this->adminUrl('admin/orders/'.$notDelivered->id))->assertOk();
        $this->assertNotContains('return_to_inventory', $response->json('data.allowed_actions'));
    }

    public function test_delayed_partial_restock_restocks_stored_quantities_once(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variants, $items] = $this->makeDeliveredOrder([['stock' => 5, 'quantity' => 10]]);
        [$variant] = $variants;
        [$item] = $items;

        $created = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Hàng về sau',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $item->id, 'quantity' => 3]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $returnId = $created->json('data.id');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 5]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'confirmed', 'fulfillment_status' => 'delivered']);

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertOk()->assertJsonPath('data.status', 'restocked');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 8, 'available' => 8]);

        $this->postJson($this->adminUrl('admin/returns/'.$returnId.'/restock'))
            ->assertStatus(400)->assertJsonPath('error', 'Return is already restocked.');
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 8]);
    }

    public function test_legacy_full_return_blocks_duplicates_and_mixing_partial(): void
    {
        $this->actingAsTenantRole('owner');
        [$order, $variants] = $this->makeDeliveredOrder([['stock' => 0, 'quantity' => 2]]);
        [$variant] = $variants;

        $payload = [
            'reason' => 'Trả toàn bộ',
            'status' => 'restocked',
        ];
        $first = $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), $payload)->assertCreated();
        $returnId = $first->json('data.id');
        $this->assertDatabaseHas('order_returns', ['id' => $returnId, 'items' => null]);
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $variant->id, 'on_hand' => 2]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled', 'fulfillment_status' => 'returned']);

        $this->postJson($this->adminUrl('admin/orders/'.$order->id.'/returns'), [
            'reason' => 'Trả nữa',
            'status' => 'restocked',
        ])->assertStatus(422);
        $this->assertSame(1, OrderReturn::where('order_id', $order->id)->count());
        [$mixedOrder, $mixedVariants, $mixedItems] = $this->makeDeliveredOrder([['stock' => 1, 'quantity' => 5]]);
        [$mixedVariant] = $mixedVariants;
        [$mixedItem] = $mixedItems;

        $this->postJson($this->adminUrl('admin/orders/'.$mixedOrder->id.'/returns'), [
            'reason' => 'Trả một phần',
            'status' => 'restocked',
            'image_media_ids' => [],
            'items' => [['order_item_id' => $mixedItem->id, 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->postJson($this->adminUrl('admin/orders/'.$mixedOrder->id.'/returns'), [
            'reason' => 'Trả toàn bộ sau khi đã trả một phần',
            'status' => 'restocked',
        ])->assertStatus(422);
        $this->assertSame(1, OrderReturn::where('order_id', $mixedOrder->id)->count());
        $this->assertDatabaseHas('inventory_levels', ['variant_id' => $mixedVariant->id, 'on_hand' => 3]);
    }

    public function test_returnable_quantity_and_action_are_admin_detail_only(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        [$order, , $items] = $this->makeDeliveredOrder([['stock' => 2, 'quantity' => 3]]);
        [$item] = $items;

        $detail = $this->getJson($this->adminUrl('admin/orders/'.$order->id))->assertOk();
        $detail->assertJsonPath('data.items.0.id', $item->id);
        $detail->assertJsonPath('data.items.0.variant_id', $item->variant_id);
        $detail->assertJsonPath('data.items.0.quantity', 3);
        $detail->assertJsonPath('data.items.0.returnable_quantity', 3);

        $index = $this->getJson($this->adminUrl('admin/orders'))->assertOk();
        $this->assertArrayNotHasKey('returnable_quantity', $index->json('data.0.items.0'));
        $this->assertArrayNotHasKey('allowed_actions', $index->json('data.0'));

        $public = $this->getJson($this->tenantUrl($domain, 'orders/'.$order->order_number))->assertOk();
        $this->assertStringNotContainsString('returnable_quantity', $public->getContent());
        $this->assertStringNotContainsString('return_to_inventory', $public->getContent());

        $nullOrder = $this->makeDeliveredOrder([['stock' => 1, 'quantity' => 2]]);
        $nullOrder[2][0]->update(['variant_id' => null]);
        $nullDetail = $this->getJson($this->adminUrl('admin/orders/'.$nullOrder[0]->id))->assertOk();
        $nullDetail->assertJsonPath('data.items.0.returnable_quantity', 0);
        $this->assertNotContains('return_to_inventory', $nullDetail->json('data.allowed_actions'));
    }
}
