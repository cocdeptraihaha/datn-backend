<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use App\Models\VariantAttributeValue;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProductFixtures;
use Tests\TenantApiTestCase;

class AttributeValueManagementTest extends TenantApiTestCase
{
    use CreatesProductFixtures;

    public function test_products_count_counts_distinct_products_on_index_show_and_writes(): void
    {
        $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'red']);
        $blue = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'blue']);

        $product = $this->makeProduct('Áo một sản phẩm nhiều SKU');
        $first = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'RED-S',
            'price' => 100000,
            'stock_quantity' => 1,
        ]);
        $second = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'RED-M',
            'price' => 100000,
            'stock_quantity' => 1,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $first->id,
            'attribute_id' => $color->id,
            'attribute_value_id' => $red->id,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $second->id,
            'attribute_id' => $color->id,
            'attribute_value_id' => $red->id,
        ]);

        $index = $this->getJson($this->adminUrl('admin/attributes'))->assertOk();
        $values = collect($index->json('data.0.values'))->keyBy('value');
        $this->assertSame(1, $values['red']['products_count']);
        $this->assertSame(0, $values['blue']['products_count']);

        $show = $this->getJson($this->adminUrl('admin/attributes/'.$color->id))->assertOk();
        $showValues = collect($show->json('data.values'))->keyBy('value');
        $this->assertSame(1, $showValues['red']['products_count']);
        $this->assertSame(0, $showValues['blue']['products_count']);

        $this->putJson($this->adminUrl('admin/attributes/values/'.$red->id), [
            'value' => 'red',
            'label' => 'Đỏ',
        ])->assertOk()->assertJsonPath('data.products_count', 1);

        $created = $this->postJson($this->adminUrl('admin/attributes/'.$color->id.'/values'), [
            'value' => 'green',
        ])->assertCreated();
        $created->assertJsonPath('data.products_count', 0);
    }

    public function test_index_loads_products_count_in_one_aggregate_query(): void
    {
        $this->actingAsTenantRole('owner');

        foreach (range(1, 4) as $index) {
            $attribute = Attribute::create(['name' => 'Thuộc tính '.$index, 'code' => 'attr-'.$index, 'type' => 'select']);

            foreach (range(1, 3) as $valueIndex) {
                AttributeValue::create(['attribute_id' => $attribute->id, 'value' => 'v-'.$index.'-'.$valueIndex]);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->adminUrl('admin/attributes'))->assertOk()->assertJsonCount(4, 'data');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $valueQueries = $queries->filter(fn (string $sql) => str_contains($sql, 'attribute_values'));
        $this->assertCount(1, $valueQueries);
    }

    public function test_update_value_preserves_identity_links_and_syncs_live_summaries(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create([
            'attribute_id' => $color->id,
            'value' => 'red',
            'label' => 'Đỏ',
            'color_code' => '#FF0000',
        ]);
        $large = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'L']);

        $product = $this->makeProduct('Áo giữ liên kết');
        $valueVariant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LINK-RED',
            'price' => 150000,
            'stock_quantity' => 9,
            'options_summary' => ['color' => 'red', 'size' => 'L'],
            'is_active' => true,
        ]);
        $labelVariant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LABEL-RED',
            'price' => 160000,
            'stock_quantity' => 4,
            'options_summary' => ['color' => 'Đỏ', 'size' => 'L'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $valueVariant->id,
            'attribute_id' => $color->id,
            'attribute_value_id' => $red->id,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $valueVariant->id,
            'attribute_id' => $size->id,
            'attribute_value_id' => $large->id,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $labelVariant->id,
            'attribute_id' => $color->id,
            'attribute_value_id' => $red->id,
        ]);

        $media = Media::create([
            'disk' => 'public',
            'path' => 'tenants/test/red.jpg',
            'url' => 'https://cdn.test/red.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 500,
        ]);
        $image = ProductImage::create([
            'product_id' => $product->id,
            'variant_id' => $valueVariant->id,
            'media_id' => $media->id,
            'sort_order' => 1,
        ]);

        $order = Order::create([
            'order_number' => 'ORD-ATTR-SNAP',
            'customer_name' => 'Khách',
            'customer_phone' => '0900000000',
            'grand_total' => 150000,
            'shipping_address' => ['address' => '1 Test'],
        ]);
        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'variant_id' => $valueVariant->id,
            'product_name' => $product->name,
            'sku' => 'LINK-RED',
            'price' => 150000,
            'quantity' => 1,
            'total' => 150000,
            'options_snapshot' => ['color' => 'red', 'size' => 'L'],
        ]);

        $this->putJson($this->adminUrl('admin/attributes/values/'.$red->id), [
            'value' => 'crimson',
            'label' => 'Đỏ',
            'color_code' => '#DC143C',
            'attribute_id' => $size->id,
        ])->assertOk()
            ->assertJsonPath('data.id', $red->id)
            ->assertJsonPath('data.attribute_id', $color->id)
            ->assertJsonPath('data.value', 'crimson')
            ->assertJsonPath('data.label', 'Đỏ')
            ->assertJsonPath('data.color_code', '#DC143C')
            ->assertJsonPath('data.products_count', 1);

        $this->assertDatabaseHas('variant_attribute_values', [
            'variant_id' => $valueVariant->id,
            'attribute_value_id' => $red->id,
        ]);
        $this->assertDatabaseHas('variant_attribute_values', [
            'variant_id' => $valueVariant->id,
            'attribute_value_id' => $large->id,
        ]);
        $this->assertDatabaseHas('variant_attribute_values', [
            'variant_id' => $labelVariant->id,
            'attribute_value_id' => $red->id,
        ]);

        $valueVariant->refresh();
        $labelVariant->refresh();
        $this->assertSame(['color' => 'crimson', 'size' => 'L'], $valueVariant->options_summary);
        $this->assertSame(['color' => 'Đỏ', 'size' => 'L'], $labelVariant->options_summary);
        $this->assertSame('LINK-RED', $valueVariant->sku);
        $this->assertSame('150000.00', $valueVariant->price);
        $this->assertSame(9, $valueVariant->stock_quantity);
        $this->assertSame($image->id, ProductImage::where('variant_id', $valueVariant->id)->value('id'));

        $this->putJson($this->adminUrl('admin/attributes/values/'.$red->id), [
            'label' => 'Đỏ thắm',
        ])->assertOk();

        $this->assertSame(['color' => 'crimson', 'size' => 'L'], $valueVariant->fresh()->options_summary);
        $this->assertSame(['color' => 'Đỏ thắm', 'size' => 'L'], $labelVariant->fresh()->options_summary);

        $storefront = $this->getJson($this->tenantUrl($domain, 'products/'.$product->id))->assertOk();
        $variants = collect($storefront->json('data.variants'))->keyBy('sku');
        $this->assertSame(['color' => 'crimson', 'size' => 'L'], $variants['LINK-RED']['options_summary']);
        $this->assertSame('Đỏ thắm', $variants['LABEL-RED']['attribute_values'][0]['label']);
        $this->assertSame('crimson', $variants['LABEL-RED']['attribute_values'][0]['value']);

        $this->assertSame(['color' => 'red', 'size' => 'L'], $orderItem->fresh()->options_snapshot);
    }

    public function test_update_value_validates_scoped_duplicates_and_field_rules(): void
    {
        $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'red']);
        AttributeValue::create(['attribute_id' => $color->id, 'value' => 'blue']);
        $large = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'L']);

        $url = $this->adminUrl('admin/attributes/values/'.$red->id);

        $this->putJson($url, ['value' => 'blue'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->putJson($url, ['value' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->putJson($url, ['label' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['label']);

        foreach (['red', 'FF0000', '#GGGGGG', '#12345', '#12', str_repeat('a', 51)] as $invalidColor) {
            $this->putJson($url, ['color_code' => $invalidColor])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['color_code']);
        }

        foreach (['#ABC', '#ABCD', '#AABBCC', '#AABBCCDD'] as $validColor) {
            $this->putJson($url, ['color_code' => $validColor])
                ->assertOk()
                ->assertJsonPath('data.color_code', $validColor);
        }

        $createUrl = $this->adminUrl('admin/attributes/'.$color->id.'/values');
        foreach (['red', 'FF0000', '#GGGGGG', '#12345', '#12'] as $invalidColor) {
            $this->postJson($createUrl, ['value' => 'v', 'color_code' => $invalidColor])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['color_code']);
        }

        foreach (['#ABC', '#ABCD', '#AABBCC', '#AABBCCDD'] as $validColor) {
            $this->postJson($createUrl, ['value' => 'v-'.$validColor, 'color_code' => $validColor])
                ->assertCreated()
                ->assertJsonPath('data.color_code', $validColor);
        }

        $this->putJson($url, ['value' => 'red', 'label' => null, 'color_code' => null])
            ->assertOk()
            ->assertJsonPath('data.value', 'red')
            ->assertJsonPath('data.label', null)
            ->assertJsonPath('data.color_code', null);

        $this->putJson($this->adminUrl('admin/attributes/values/'.$large->id), ['value' => 'red'])
            ->assertOk()
            ->assertJsonPath('data.value', 'red');

        $this->postJson($this->adminUrl('admin/attributes/'.$color->id.'/values'), ['value' => 'blue'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->putJson($this->adminUrl('admin/attributes/values/999999'), ['value' => 'ghost'])
            ->assertNotFound();
    }

    public function test_in_use_value_and_parent_attribute_cannot_be_deleted(): void
    {
        $this->actingAsTenantRole('owner');

        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'red']);
        $unused = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'unused']);
        $size = Attribute::create(['name' => 'Kích cỡ', 'code' => 'size', 'type' => 'select']);
        $freeAttribute = Attribute::create(['name' => 'Tự do', 'code' => 'free', 'type' => 'text']);

        $product = $this->makeProduct('Áo dùng màu');
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'IN-USE-RED',
            'price' => 100000,
            'stock_quantity' => 1,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $variant->id,
            'attribute_id' => $color->id,
            'attribute_value_id' => $red->id,
        ]);

        $this->deleteJson($this->adminUrl('admin/attributes/values/'.$red->id))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Giá trị thuộc tính đang được dùng cho sản phẩm, không thể xóa.');
        $this->assertDatabaseHas('attribute_values', ['id' => $red->id]);

        $this->deleteJson($this->adminUrl('admin/attributes/'.$color->id))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Thuộc tính đang được dùng cho sản phẩm, không thể xóa.');
        $this->assertDatabaseHas('attributes', ['id' => $color->id]);
        $this->assertDatabaseHas('attribute_values', ['id' => $red->id]);

        $this->deleteJson($this->adminUrl('admin/attributes/values/'.$unused->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa giá trị thuộc tính thành công']);
        $this->assertDatabaseMissing('attribute_values', ['id' => $unused->id]);

        $this->deleteJson($this->adminUrl('admin/attributes/'.$size->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa thuộc tính thành công']);

        $this->deleteJson($this->adminUrl('admin/attributes/'.$freeAttribute->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa thuộc tính thành công']);
    }

    public function test_permissions_and_tenant_membership_guard_value_writes(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'red']);
        $url = $this->adminUrl('admin/attributes/values/'.$red->id);

        $this->getJson($this->adminUrl('admin/attributes'))->assertOk();
        $this->putJson($url, ['value' => 'crimson'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->postJson($this->adminUrl('admin/attributes/'.$color->id.'/values'), ['value' => 'black'])->assertForbidden();
        $this->assertSame('red', $red->fresh()->value);

        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());

        $staff = User::factory()->create();
        UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['attributes.view', 'attributes.manage'],
        ]);
        Sanctum::actingAs($staff);
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($url, ['value' => 'crimson'])
            ->assertOk()
            ->assertJsonPath('data.value', 'crimson');

        [, , $otherDomain] = $this->actingAsTenantRole('owner');
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($url, ['value' => 'blocked'])
            ->assertForbidden();
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->deleteJson($url)
            ->assertForbidden();
        $this->assertStringNotContainsString($otherDomain, $domain);
    }
}
