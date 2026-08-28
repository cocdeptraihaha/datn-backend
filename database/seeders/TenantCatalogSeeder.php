<?php

namespace Database\Seeders;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use Illuminate\Database\Seeder;

class TenantCatalogSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Fashion Store: Fixed columns + JSON specs (Chất liệu, Xuất xứ) + Variants (Size x Color)
        $fashionCat = Category::create([
            'name' => 'Thời Trang Nam',
            'slug' => 'thoi-trang-nam',
        ]);

        $sizeAttr = Attribute::create([
            'name' => 'Kích cỡ',
            'code' => 'size',
            'type' => 'select',
        ]);
        $valM = AttributeValue::create(['attribute_id' => $sizeAttr->id, 'value' => 'M', 'label' => 'Size M']);
        $valL = AttributeValue::create(['attribute_id' => $sizeAttr->id, 'value' => 'L', 'label' => 'Size L']);

        $colorAttr = Attribute::create([
            'name' => 'Màu sắc',
            'code' => 'color',
            'type' => 'color',
        ]);
        $valRed = AttributeValue::create(['attribute_id' => $colorAttr->id, 'value' => 'Đỏ', 'color_code' => '#FF0000']);
        $valBlack = AttributeValue::create(['attribute_id' => $colorAttr->id, 'value' => 'Đen', 'color_code' => '#000000']);

        // Fashion Product: Cột cố định + specs JSON linh hoạt
        $polo = Product::create([
            'category_id' => $fashionCat->id,
            'name' => 'Áo Polo Nam Cao Cấp',
            'slug' => 'ao-polo-nam-cao-cap',
            'description' => 'Áo polo chất liệu cotton thoáng mát',
            'brand' => 'Coolmate',
            'base_price' => 250000,
            'specs' => [
                'origin' => 'Việt Nam',
                'material' => '95% Cotton, 5% Spandex',
                'care_instructions' => 'Giặt máy nước lạnh',
            ],
            'is_active' => true,
        ]);

        // Variant: Đỏ - M
        $varRedM = ProductVariant::create([
            'product_id' => $polo->id,
            'sku' => 'POLO-RED-M',
            'price' => 250000,
            'compare_at_price' => 300000,
            'stock_quantity' => 50,
            'options_summary' => ['color' => 'Đỏ', 'size' => 'M'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $varRedM->id, 'attribute_id' => $colorAttr->id, 'attribute_value_id' => $valRed->id]);
        VariantAttributeValue::create(['variant_id' => $varRedM->id, 'attribute_id' => $sizeAttr->id, 'attribute_value_id' => $valM->id]);

        // Variant: Đen - L
        $varBlackL = ProductVariant::create([
            'product_id' => $polo->id,
            'sku' => 'POLO-BLK-L',
            'price' => 260000,
            'compare_at_price' => 300000,
            'stock_quantity' => 30,
            'options_summary' => ['color' => 'Đen', 'size' => 'L'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $varBlackL->id, 'attribute_id' => $colorAttr->id, 'attribute_value_id' => $valBlack->id]);
        VariantAttributeValue::create(['variant_id' => $varBlackL->id, 'attribute_id' => $sizeAttr->id, 'attribute_value_id' => $valL->id]);

        // 2. Electronics Store: Fixed columns + JSON specs (CPU, Màn hình, Pin) + Variants (RAM x SSD)
        $techCat = Category::create([
            'name' => 'Laptop & Linh Kiện',
            'slug' => 'laptop-linh-kien',
        ]);

        $ramAttr = Attribute::create([
            'name' => 'RAM',
            'code' => 'ram',
            'type' => 'select',
        ]);
        $valRam16 = AttributeValue::create(['attribute_id' => $ramAttr->id, 'value' => '16GB']);
        $valRam32 = AttributeValue::create(['attribute_id' => $ramAttr->id, 'value' => '32GB']);

        $ssdAttr = Attribute::create([
            'name' => 'Ổ cứng SSD',
            'code' => 'storage',
            'type' => 'select',
        ]);
        $valSsd512 = AttributeValue::create(['attribute_id' => $ssdAttr->id, 'value' => '512GB']);
        $valSsd1TB = AttributeValue::create(['attribute_id' => $ssdAttr->id, 'value' => '1TB']);

        // Tech Product: Cột cố định + specs JSON cho phần cứng
        $laptop = Product::create([
            'category_id' => $techCat->id,
            'name' => 'Laptop Gaming Pro 15',
            'slug' => 'laptop-gaming-pro-15',
            'description' => 'Laptop chơi game hiệu năng cao',
            'brand' => 'Asus',
            'base_price' => 25000000,
            'specs' => [
                'cpu' => 'Intel Core i7-14700HX',
                'gpu' => 'NVIDIA RTX 4060 8GB',
                'display' => '15.6 inch 2K 165Hz',
                'battery' => '90Wh',
                'weight_kg' => 2.2,
            ],
            'is_active' => true,
        ]);

        // Variant: 16GB - 512GB
        $var16_512 = ProductVariant::create([
            'product_id' => $laptop->id,
            'sku' => 'LP-16G-512G',
            'price' => 25000000,
            'stock_quantity' => 10,
            'options_summary' => ['ram' => '16GB', 'storage' => '512GB'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $var16_512->id, 'attribute_id' => $ramAttr->id, 'attribute_value_id' => $valRam16->id]);
        VariantAttributeValue::create(['variant_id' => $var16_512->id, 'attribute_id' => $ssdAttr->id, 'attribute_value_id' => $valSsd512->id]);

        // Variant: 32GB - 1TB
        $var32_1TB = ProductVariant::create([
            'product_id' => $laptop->id,
            'sku' => 'LP-32G-1TB',
            'price' => 31000000,
            'stock_quantity' => 5,
            'options_summary' => ['ram' => '32GB', 'storage' => '1TB'],
            'is_active' => true,
        ]);
        VariantAttributeValue::create(['variant_id' => $var32_1TB->id, 'attribute_id' => $ramAttr->id, 'attribute_value_id' => $valRam32->id]);
        VariantAttributeValue::create(['variant_id' => $var32_1TB->id, 'attribute_id' => $ssdAttr->id, 'attribute_value_id' => $valSsd1TB->id]);
    }
}
