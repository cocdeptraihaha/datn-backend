<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Database\Seeder;

class TenantSampleStoreSeeder extends Seeder
{
    public function run(): void
    {
        $category = Category::firstOrCreate(
            ['slug' => 'san-pham-mau'],
            ['name' => 'Sản phẩm mẫu'],
        );

        $media = Media::firstOrCreate(
            ['path' => 'samples/sample-product.jpg'],
            [
                'disk' => 'public',
                'url' => 'https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=800&auto=format&fit=crop&q=80',
                'mime_type' => 'image/jpeg',
                'size_bytes' => 0,
                'alt_text' => 'Sản phẩm mẫu',
            ],
        );

        $product = Product::firstOrCreate(
            ['slug' => 'san-pham-mau'],
            [
                'category_id' => $category->id,
                'name' => 'Sản phẩm mẫu',
                'description' => 'Sản phẩm mẫu đầy đủ thông tin để cửa hàng mới có thể bán ngay.',
                'brand' => 'DATN',
                'base_price' => 199000,
                'specs' => [
                    'origin' => 'Việt Nam',
                    'material' => 'Cao cấp',
                    'warranty' => '12 tháng',
                ],
                'is_active' => true,
            ],
        );

        ProductVariant::firstOrCreate(
            ['sku' => 'SAMPLE-001'],
            [
                'product_id' => $product->id,
                'price' => 199000,
                'compare_at_price' => 249000,
                'stock_quantity' => 50,
                'options_summary' => ['size' => 'M'],
                'is_active' => true,
            ],
        );

        ProductVariant::firstOrCreate(
            ['sku' => 'SAMPLE-002'],
            [
                'product_id' => $product->id,
                'price' => 219000,
                'compare_at_price' => 269000,
                'stock_quantity' => 30,
                'options_summary' => ['size' => 'L'],
                'is_active' => true,
            ],
        );

        ProductImage::firstOrCreate(
            ['product_id' => $product->id, 'media_id' => $media->id],
            ['is_thumbnail' => true, 'sort_order' => 0],
        );
    }
}
