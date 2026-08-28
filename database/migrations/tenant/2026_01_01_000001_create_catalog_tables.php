<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Categories (Danh mục sản phẩm)
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->timestamps();
        });

        // 2. Products (Cột cố định thường query + JSONB specs động)
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('brand')->nullable();
            $table->decimal('base_price', 14, 2)->default(0);
            $table->json('specs')->nullable(); // EAV Hybrid: thông tin động tùy ngành (xuất xứ, chất liệu, chip,...)
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 3. Attributes (Thuộc tính tạo biến thể: Size, Màu, RAM,...)
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // Tên hiển thị: "Kích cỡ", "RAM"
            $table->string('code')->unique(); // Mã định danh: "size", "ram"
            $table->string('type')->default('select'); // select, text, number, color
            $table->timestamps();
        });

        // 4. Attribute Values (Giá trị biến thể: S, M, L, 16GB, Đỏ,...)
        Schema::create('attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->string('value'); // "16GB", "Đỏ", "XL"
            $table->string('label')->nullable();
            $table->string('color_code')->nullable();
            $table->timestamps();
        });

        // 5. Product Variants (Biến thể SKU thực tế: Size x Color)
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('sku')->unique();
            $table->decimal('price', 14, 2);
            $table->decimal('compare_at_price', 14, 2)->nullable();
            $table->integer('stock_quantity')->default(0);
            $table->string('barcode')->nullable();
            $table->json('options_summary')->nullable(); // Cache nhanh: {"size": "M", "color": "Đỏ"}
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 6. Variant Attribute Values (Liên kết biến thể với EAV Attribute Values)
        Schema::create('variant_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->foreignId('attribute_value_id')->constrained('attribute_values')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['variant_id', 'attribute_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_attribute_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
    }
};
