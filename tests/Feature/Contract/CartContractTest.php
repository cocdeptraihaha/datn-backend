<?php

namespace Tests\Feature\Contract;

use App\Models\Product;
use App\Models\ProductVariant;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class CartContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const CART_KEYS = ['id', 'customer_id', 'session_id', 'created_at', 'updated_at', 'items'];

    private const ITEM_KEYS = ['id', 'cart_id', 'variant_id', 'quantity', 'created_at', 'updated_at', 'variant'];

    public function test_show_wraps_the_cart_in_data_and_the_session_in_meta(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $response = $this->getJson($this->tenantUrl($domain, 'cart'))->assertOk();

        $this->assertEnvelope($response, ['session_id']);
        $this->assertJsonKeys($response, self::CART_KEYS);
        // Giỏ rỗng vẫn phải là [] chứ không phải null/thiếu key.
        $response->assertJsonPath('data.items', []);
        $this->assertNotEmpty($response->json('meta.session_id'));
    }

    public function test_add_item_returns_the_cart_in_data(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);

        $response = $this->postJson($this->tenantUrl($domain, 'cart/items'), [
            'variant_id' => $variant->id,
            'quantity' => 2,
        ])->assertOk();

        $response->assertJsonPath('message', 'Đã thêm sản phẩm vào giỏ hàng');
        $this->assertJsonKeys($response, self::CART_KEYS);
        $this->assertArrayHasKey('session_id', $response->json('meta'));
        $response->assertJsonPath('data.items.0.quantity', 2);
    }

    public function test_cart_item_payload_keeps_the_variant_and_product_blocks(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);

        $item = $this->postJson($this->tenantUrl($domain, 'cart/items'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
        ])->json('data.items.0');

        foreach (self::ITEM_KEYS as $key) {
            $this->assertArrayHasKey($key, $item, "item thiếu key [{$key}]");
        }
        // FE đọc variant.sku / variant.price / product.name / thumbnail.media.url.
        $this->assertSame($variant->sku, $item['variant']['sku']);
        $this->assertArrayHasKey('product', $item['variant']);
        $this->assertArrayHasKey('thumbnail', $item['variant']['product']);
    }

    public function test_update_item_returns_the_cart_in_data(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);

        $itemId = $this->withHeader('X-Cart-Session', 'update-session')
            ->postJson($this->tenantUrl($domain, 'cart/items'), [
                'variant_id' => $variant->id,
                'quantity' => 1,
            ])->json('data.items.0.id');

        $this->withHeader('X-Cart-Session', 'update-session')
            ->putJson($this->tenantUrl($domain, 'cart/items/'.$itemId), ['quantity' => 5])
            ->assertOk()
            ->assertJsonPath('message', 'Cập nhật giỏ hàng thành công')
            ->assertJsonPath('data.items.0.quantity', 5);
    }

    public function test_remove_item_leaves_an_empty_items_array(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);

        $itemId = $this->postJson($this->tenantUrl($domain, 'cart/items'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
        ])->json('data.items.0.id');

        $this->deleteJson($this->tenantUrl($domain, 'cart/items/'.$itemId))
            ->assertOk()
            ->assertJsonPath('message', 'Đã xóa sản phẩm khỏi giỏ')
            ->assertJsonPath('data.items', []);
    }

    public function test_stock_limits_keep_their_422_message_body(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 3);

        $response = $this->postJson($this->tenantUrl($domain, 'cart/items'), [
            'variant_id' => $variant->id,
            'quantity' => 5,
        ])->assertStatus(422);

        $this->assertStringContainsString('tồn kho không đủ', $response->json('message'));
    }

    public function test_adding_beyond_stock_after_an_existing_quantity_is_rejected(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 4);

        $this->withHeader('X-Cart-Session', 'stock-session')
            ->postJson($this->tenantUrl($domain, 'cart/items'), [
                'variant_id' => $variant->id,
                'quantity' => 3,
            ])->assertOk();

        $response = $this->withHeader('X-Cart-Session', 'stock-session')
            ->postJson($this->tenantUrl($domain, 'cart/items'), [
                'variant_id' => $variant->id,
                'quantity' => 3,
            ])->assertStatus(422);

        $this->assertStringContainsString('vượt quá tồn kho', $response->json('message'));
    }

    public function test_the_cart_session_header_scopes_the_cart(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $variant = $this->makeVariant(stock: 10);

        $this->withHeader('X-Cart-Session', 'session-abc')
            ->postJson($this->tenantUrl($domain, 'cart/items'), [
                'variant_id' => $variant->id,
                'quantity' => 1,
            ])->assertOk()->assertJsonPath('meta.session_id', 'session-abc');

        // Phiên khác phải là giỏ khác.
        $this->withHeader('X-Cart-Session', 'session-xyz')
            ->getJson($this->tenantUrl($domain, 'cart'))
            ->assertOk()
            ->assertJsonPath('meta.session_id', 'session-xyz')
            ->assertJsonPath('data.items', []);
    }

    private function makeVariant(int $stock): ProductVariant
    {
        $product = Product::create([
            'name' => 'Áo '.uniqid(),
            'slug' => 'ao-'.uniqid(),
            'base_price' => 100000,
            'is_active' => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.uniqid(),
            'price' => 100000,
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }
}
