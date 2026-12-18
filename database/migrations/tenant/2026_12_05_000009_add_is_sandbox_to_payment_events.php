<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_events', function (Blueprint $table) {
            $table->boolean('is_sandbox')->default(false)->after('amount_dong');
            $table->index(['event_type', 'is_sandbox']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropIndex(['event_type', 'is_sandbox']);
            $table->dropColumn('is_sandbox');
        });
    }
};
