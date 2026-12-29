<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_email_otps', function (Blueprint $table) {
            // Legacy challenges have no provable tenant. Only new scoped codes may be verified.
            $table->string('tenant_id')->nullable();
            $table->index(['tenant_id', 'email', 'used_at'], 'customer_email_otps_tenant_email_used_idx');
        });
    }

    public function down(): void
    {
        Schema::table('customer_email_otps', function (Blueprint $table) {
            $table->dropIndex('customer_email_otps_tenant_email_used_idx');
            $table->dropColumn('tenant_id');
        });
    }
};
