<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_hub_connections', function (Blueprint $table) {
            $table->string('qr_status', 32)->default('not_linked');
        });

        // Legacy versions only persisted accounts verified as active, API-connected
        // MB/ACB accounts. Preserve those already verified links on upgrade.
        DB::table('bank_hub_connections')
            ->whereIn('bank_bin', ['970422', '970416'])
            ->whereNotNull('account_xid')
            ->whereNotNull('accounts_checked_at')
            ->update(['qr_status' => 'ready']);
    }

    public function down(): void
    {
        // Older code treats an active-looking MB/ACB row as QR-ready. Refuse
        // rollback if it would remove that distinction; leave all data intact.
        if (DB::table('bank_hub_connections')
            ->whereIn('bank_bin', ['970422', '970416'])
            ->whereNotNull('account_xid')
            ->where('qr_status', '!=', 'ready')
            ->exists()) {
            throw new RuntimeException('Rollback would expose a non-QR-ready Bank Hub connection to legacy checkout.');
        }

        Schema::table('bank_hub_connections', function (Blueprint $table) {
            $table->dropColumn('qr_status');
        });
    }
};
