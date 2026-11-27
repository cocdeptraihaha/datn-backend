<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_hub_connections', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->unique();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->uuid('company_xid')->nullable()->unique();
            $table->uuid('account_xid')->nullable();
            $table->string('bank_bin', 6)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('account_number', 34)->nullable();
            $table->string('account_holder')->nullable();
            $table->timestamp('accounts_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_hub_connections');
    }
};
