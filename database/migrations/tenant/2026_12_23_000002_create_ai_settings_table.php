<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('storefront')->default(false);
            $table->boolean('merchant')->default(false);
            $table->boolean('products')->default(false);
            $table->boolean('inventory')->default(false);
            $table->boolean('orders')->default(false);
            $table->boolean('revenue')->default(false);
            $table->boolean('promotions')->default(false);
            $table->boolean('descriptions')->default(false);
            $table->boolean('promotion_ideas')->default(false);
            $table->boolean('layout_create')->default(false);
            $table->boolean('layout_reorder')->default(false);
            $table->boolean('layout_colors')->default(false);
            $table->boolean('layout_copy')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_settings');
    }
};
