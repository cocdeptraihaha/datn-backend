<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('subscriptions', 'renewal_reminders_enabled')) {
                $table->boolean('renewal_reminders_enabled')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            if (Schema::hasColumn('subscriptions', 'renewal_reminders_enabled')) {
                $table->dropColumn('renewal_reminders_enabled');
            }
        });
    }
};
