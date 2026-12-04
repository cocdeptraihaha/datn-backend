<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_notification_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('cutoff_order_id')->default(0);
            $table->timestamps();
        });

        // Forward-only cutoff: everything up to the current maximum order id is
        // treated as history and never counts as unread. An empty tenant keeps
        // zero so every order created afterwards is unread.
        DB::table('order_notification_settings')->insert([
            'id' => 1,
            'cutoff_order_id' => (int) DB::table('orders')->max('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_notification_settings');
    }
};
