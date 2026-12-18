<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('simulation_requested_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('bank_hub_payments', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
            $table->dropColumn('expires_at');
        });
    }
};
