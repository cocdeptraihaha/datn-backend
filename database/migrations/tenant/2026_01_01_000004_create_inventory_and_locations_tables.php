<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Locations (Địa điểm kho / Chi nhánh cửa hàng)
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

        // 2. Inventory Levels (Cân bằng tồn kho đa trạng thái theo từng kho)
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

        // 3. Inventory Reservations (Giữ chỗ tồn kho khi checkout - chống overselling)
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

        // 4. Inventory Movements (Sổ cái lịch sử biến động kho)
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

        // 5. Stock Transfers (Phiếu điều chuyển kho nội bộ)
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

        // 6. Stock Transfer Items (Chi tiết mặt hàng trong phiếu chuyển kho)
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity_sent');
            $table->integer('quantity_received')->default(0);
            $table->timestamps();

            $table->unique(['stock_transfer_id', 'variant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_reservations');
        Schema::dropIfExists('inventory_levels');
        Schema::dropIfExists('locations');
    }
};
