<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->string('simulation_state', 20)->nullable();
            $table->string('simulation_reference', 100)->nullable();
        });

        DB::table('bank_hub_payments')
            ->whereNotNull('simulation_requested_at')
            ->whereNull('simulation_state')
            ->update(['simulation_state' => 'uncertain']);
    }

    public function down(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->dropColumn(['simulation_state', 'simulation_reference']);
        });
    }
};
