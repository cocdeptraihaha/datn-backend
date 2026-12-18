<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('kind', 20)->default('slip')->after('status');
            $table->json('snapshot')->nullable()->after('kind');
            $table->timestamp('issued_at')->nullable()->after('snapshot');
            $table->unsignedBigInteger('issued_by')->nullable()->after('issued_at');
            $table->timestamp('voided_at')->nullable()->after('issued_by');
            $table->unsignedBigInteger('voided_by')->nullable()->after('voided_at');
            $table->string('void_reason', 500)->nullable()->after('voided_by');
        });

        if (! Schema::hasTable('invoice_number_sequences')) {
            Schema::create('invoice_number_sequences', function (Blueprint $table) {
                $table->string('name', 64)->primary();
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();
            });

            DB::table('invoice_number_sequences')->insert([
                'name' => 'invoice',
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $hasDuplicateOrders = DB::table('invoices')
            ->select('order_id')
            ->groupBy('order_id')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->exists();

        if (! $hasDuplicateOrders) {
            if (! Schema::hasIndex('invoices', 'invoices_order_id_unique')) {
                Schema::table('invoices', function (Blueprint $table) {
                    $table->unique('order_id');
                });
            }
        } elseif (! Schema::hasIndex('invoices', 'invoices_order_id_index')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->index('order_id');
            });
        }
    }

    public function down(): void
    {
        $indexes = Schema::getIndexListing('invoices');

        if (in_array('invoices_order_id_unique', $indexes, true)) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropUnique('invoices_order_id_unique');
            });
        }

        if (in_array('invoices_order_id_index', $indexes, true)) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex('invoices_order_id_index');
            });
        }

        Schema::dropIfExists('invoice_number_sequences');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn([
                'kind', 'snapshot', 'issued_at', 'issued_by',
                'voided_at', 'voided_by', 'void_reason',
            ]);
        });
    }
};
