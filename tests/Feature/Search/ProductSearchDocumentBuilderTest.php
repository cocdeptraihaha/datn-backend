<?php

namespace Tests\Feature\Search;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use App\Services\Search\ProductSearchDocumentBuilder;
use Tests\TenantApiTestCase;

class ProductSearchDocumentBuilderTest extends TenantApiTestCase
{
    private ProductSearchDocumentBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new ProductSearchDocumentBuilder;
    }

    public function test_build_includes_searchable_fields_and_excludes_commercial_data_and_urls(): void
    {
        $category = Category::create(['name' => 'Dụng cụ nhà bếp', 'slug' => 'dung-cu-bep']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Chảo chống dính đá mây 28cm',
            'slug' => 'chao-chong-dinh',
            'description' => '<p>Dùng để <strong>chiên trứng</strong> và rán cá.</p><img src="https://cdn.example.com/chao.jpg">',
            'brand' => 'Sunhouse',
            'base_price' => 199000,
            'specs' => [
                'material' => 'Hợp kim nhôm',
                'diameter' => '28cm',
                'price' => '199000',
                'image_url' => 'https://cdn.example.com/chao.jpg',
                'usage' => 'Chiên trứng, rán cá',
            ],
            'is_active' => true,
        ]);

        $attribute = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'select']);
        $value = AttributeValue::create(['attribute_id' => $attribute->id, 'value' => 'Đỏ', 'label' => 'Màu đỏ']);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CHAO-DO',
            'price' => 199000,
            'stock_quantity' => 12,
            'options_summary' => ['color' => 'Đỏ'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create([
            'variant_id' => $variant->id,
            'attribute_id' => $attribute->id,
            'attribute_value_id' => $value->id,
        ]);
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CHAO-AN',
            'price' => 209000,
            'stock_quantity' => 4,
            'options_summary' => ['size' => 'Không hiển thị'],
            'is_active' => false,
        ]);

        $document = $this->builder->build($product);

        $this->assertStringContainsString('Chảo chống dính đá mây 28cm', $document);
        $this->assertStringContainsString('Dụng cụ nhà bếp', $document);
        $this->assertStringContainsString('Sunhouse', $document);
        $this->assertStringContainsString('chiên trứng', $document);
        $this->assertStringContainsString('Hợp kim nhôm', $document);
        $this->assertStringContainsString('Chiên trứng, rán cá', $document);
        $this->assertStringContainsString('Màu sắc: Màu đỏ', $document);
        $this->assertStringNotContainsString('<', $document);
        $this->assertStringNotContainsString('199000', $document);
        $this->assertStringNotContainsString('cdn.example.com', $document);
        $this->assertStringNotContainsString('Không hiển thị', $document);
        $this->assertStringNotContainsString('CHAO-DO', $document);
    }

    public function test_hash_is_deterministic_and_ignores_price_stock_and_timestamps(): void
    {
        $category = Category::create(['name' => 'Nhà bếp', 'slug' => 'nha-bep']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Nồi cơm điện',
            'slug' => 'noi-com-1',
            'description' => 'Nấu cơm cho gia đình',
            'brand' => 'Toshiba',
            'base_price' => 500000,
            'specs' => ['capacity' => '1.8L'],
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'NCE-1',
            'price' => 500000,
            'stock_quantity' => 5,
            'options_summary' => ['color' => 'Trắng'],
            'is_active' => true,
        ]);

        $hash = $this->builder->hash($product);

        $product->update(['base_price' => 650000]);
        $variant->update(['price' => 640000, 'stock_quantity' => 0]);

        $this->assertSame($hash, $this->builder->hash($product->fresh()));

        $equivalent = Product::create([
            'category_id' => $category->id,
            'name' => 'Nồi cơm điện',
            'slug' => 'noi-com-2',
            'description' => 'Nấu cơm cho gia đình',
            'brand' => 'Toshiba',
            'base_price' => 999000,
            'specs' => ['capacity' => '1.8L'],
            'is_active' => true,
        ]);
        ProductVariant::create([
            'product_id' => $equivalent->id,
            'sku' => 'NCE-2',
            'price' => 999000,
            'stock_quantity' => 99,
            'options_summary' => ['color' => 'Trắng'],
            'is_active' => true,
        ]);

        $this->assertSame($hash, $this->builder->hash($equivalent));

        $equivalent->update(['description' => 'Nấu cơm và hấp thực phẩm']);
        $this->assertNotSame($hash, $this->builder->hash($equivalent->fresh()));
    }

    public function test_hash_is_stable_when_spec_and_option_order_changes(): void
    {
        $product = Product::create([
            'name' => 'Bình giữ nhiệt',
            'slug' => 'binh-giu-nhiet',
            'description' => 'Bình inox giữ nhiệt',
            'base_price' => 150000,
            'specs' => ['material' => 'Inox 304', 'capacity' => '500ml'],
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'BGN-1',
            'price' => 150000,
            'options_summary' => ['size' => '500ml', 'color' => 'Xanh'],
            'is_active' => true,
        ]);

        $first = $this->builder->hash($product);

        $product->update(['specs' => ['capacity' => '500ml', 'material' => 'Inox 304']]);
        $variant->update(['options_summary' => ['color' => 'Xanh', 'size' => '500ml']]);

        $this->assertSame($first, $this->builder->hash($product->fresh()));
    }
}
