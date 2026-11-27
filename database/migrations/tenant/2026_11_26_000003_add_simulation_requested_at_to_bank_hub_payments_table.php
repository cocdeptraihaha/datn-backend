<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->timestamp('simulation_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->dropColumn('simulation_requested_at');
        });
    }
};
