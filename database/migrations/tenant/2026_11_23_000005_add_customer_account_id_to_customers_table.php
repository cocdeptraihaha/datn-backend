<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // Points to customer_accounts in the central database; no cross-database FK.
            $table->unsignedBigInteger('customer_account_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['customer_account_id']);
            $table->dropColumn('customer_account_id');
        });
    }
};
