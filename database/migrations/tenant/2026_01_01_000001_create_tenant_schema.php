<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Media (dùng chung cho ảnh sản phẩm, ảnh review, ảnh minh chứng đổi trả, ảnh danh mục)
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 50)->default('public'); // public, s3, gcs
            $table->string('path', 500);
            $table->string('url', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('alt_text', 255)->nullable();
            $table->timestamps();
        });

        // Categories (Danh mục sản phẩm; chỉ category gốc dùng media_id làm ảnh đại diện)
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->timestamps();
        });

        // Products (Cột cố định thường query + JSONB specs động)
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

            $table->index('category_id');
            $table->index('is_active'); // Equivalent to 'status'
        });

        // Attributes (Thuộc tính tạo biến thể: Size, Màu, RAM,...)
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // Tên hiển thị: "Kích cỡ", "RAM"
            $table->string('code')->unique(); // Mã định danh: "size", "ram"
            $table->string('type')->default('select'); // select, text, number, color
            $table->timestamps();
        });

        // Attribute Values (Giá trị biến thể: S, M, L, 16GB, Đỏ,...)
        Schema::create('attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->string('value'); // "16GB", "Đỏ", "XL"
            $table->string('label')->nullable();
            $table->string('color_code')->nullable();
            $table->timestamps();
        });

        // Product Variants (Biến thể SKU thực tế: Size x Color)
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

            $table->index('sku');
        });

        // Variant Attribute Values (Liên kết biến thể với EAV Attribute Values)
        Schema::create('variant_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->foreignId('attribute_value_id')->constrained('attribute_values')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['variant_id', 'attribute_id']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->boolean('is_thumbnail')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // Customers (Khách hàng của store)
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->index();
            $table->string('phone', 32)->index();
            $table->string('password')->nullable();
            $table->string('gender', 20)->nullable();
            $table->json('default_address')->nullable();
            $table->integer('loyalty_points')->default(0);
            $table->timestamps();
        });

        // Carts (Giỏ hàng của khách)
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('session_id', 128)->nullable()->index();
            $table->timestamps();
        });

        // Cart Items (Chi tiết giỏ hàng)
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity')->default(1);
            $table->timestamps();

            $table->unique(['cart_id', 'variant_id']);
        });

        // Orders (Đơn hàng)
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 32)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 32);
            $table->string('customer_email')->nullable();
            $table->string('status', 30)->default('open'); // open, confirmed, completed, cancelled
            $table->string('financial_status', 30)->default('pending'); // pending, paid, refunded
            $table->string('fulfillment_status', 30)->default('unfulfilled'); // unfulfilled, fulfilled
            $table->string('payment_method', 50)->default('cod'); // cod, vnpay, banking
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_total', 14, 2)->default(0);
            $table->decimal('shipping_total', 14, 2)->default(0);
            $table->decimal('grand_total', 14, 2);
            $table->json('shipping_address');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Order Items (Snapshot sản phẩm lúc đặt hàng)
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('product_name');
            $table->string('variant_title')->nullable();
            $table->string('sku', 64);
            $table->decimal('price', 14, 2);
            $table->integer('quantity');
            $table->decimal('total', 14, 2);
            $table->json('options_snapshot')->nullable();
            $table->timestamps();
        });

        Schema::create('fulfillments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->string('tracking_number')->nullable();
            $table->string('shipping_provider')->nullable();
            $table->timestamps();
        });

        // Order Returns (Đổi trả; image_media_ids là JSON danh sách ảnh minh chứng)
        Schema::create('order_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
            $table->string('reason')->nullable();
            $table->enum('status', ['pending', 'received', 'restocked'])->default('pending');
            $table->json('image_media_ids')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_segments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('criteria')->nullable();
            $table->timestamps();
        });

        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->enum('type', ['percentage', 'fixed']);
            $table->decimal('value', 10, 2);
            $table->decimal('min_requirement', 10, 2)->nullable();
            $table->integer('usage_limit')->nullable();
            $table->timestamp('start_date')->nullable();
            $table->timestamp('end_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Locations (Địa điểm kho / Chi nhánh cửa hàng)
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 50)->unique();
            $table->string('address')->nullable();
            $table->integer('province_id')->nullable();
            $table->integer('district_id')->nullable();
            $table->boolean('is_fulfillment')->default(true);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Inventory Levels (Cân bằng tồn kho đa trạng thái theo từng kho)
        Schema::create('inventory_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('on_hand')->default(0);      // Hàng vật lý thực tế trong kho
            $table->integer('committed')->default(0);    // Hàng đã có đơn đặt chờ xuất
            $table->integer('available')->default(0);    // Hàng khả dụng bán (on_hand - committed)
            $table->integer('incoming')->default(0);     // Hàng đang nhập về
            $table->timestamps();

            $table->unique(['location_id', 'variant_id']);
        });

        // Inventory Reservations (Giữ chỗ tồn kho khi checkout - chống overselling)
        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('checkout_id', 64)->index();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity');
            $table->string('status', 30)->default('reserved'); // reserved, committed, released
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        // Inventory Movements (Sổ cái lịch sử biến động kho)
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity_delta');           // Biến động (+/-)
            $table->integer('balance_after');            // Số dư sau biến động
            $table->string('action_type', 40);           // purchase_receive, order_commit, order_fulfill, return_restock, transfer_in, transfer_out, adjustment
            $table->string('reference_type', 50)->nullable(); // Order, Transfer, ManualAdjustment
            $table->string('reference_id', 64)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['variant_id', 'location_id']);
            $table->index(['reference_type', 'reference_id']);
        });

        // Stock Transfers (Phiếu điều chuyển kho nội bộ)
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_number', 50)->unique();
            $table->foreignId('from_location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('to_location_id')->constrained('locations')->restrictOnDelete();
            $table->string('status', 30)->default('draft'); // draft, in_transit, completed, cancelled
            $table->text('notes')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Stock Transfer Items (Chi tiết mặt hàng trong phiếu chuyển kho)
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity_sent');
            $table->integer('quantity_received')->default(0);
            $table->timestamps();

            $table->unique(['stock_transfer_id', 'variant_id']);
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('topic');
            $table->string('target_url');
            $table->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->string('status');
            $table->integer('response_code')->nullable();
            $table->json('payload')->nullable();
            $table->text('response_body')->nullable();
            $table->timestamps();
        });

        // Reviews + ảnh review (tối đa 5 ảnh mỗi review, xử lý ở tầng ứng dụng)
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->tinyInteger('rating')->unsigned(); // 1-5
            $table->text('comment')->nullable();
            $table->string('status')->default('pending'); // pending, approved, rejected
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'status']);
        });

        Schema::create('review_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // Site pages (Puck editor; draft/published tách biệt)
        Schema::create('site_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('title', 180);
            $table->string('published_title', 180)->nullable();
            $table->string('page_type', 24);
            $table->jsonb('draft_data');
            $table->jsonb('published_data')->nullable();
            $table->unsignedInteger('draft_version')->default(1);
            $table->unsignedInteger('published_version')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_pages');
        Schema::dropIfExists('review_images');
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhooks');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_reservations');
        Schema::dropIfExists('inventory_levels');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('discounts');
        Schema::dropIfExists('customer_segments');
        Schema::dropIfExists('order_returns');
        Schema::dropIfExists('fulfillments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('variant_attribute_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('media');
    }
};
