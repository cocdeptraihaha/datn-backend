<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    private const VECTOR_DIMENSIONS = 768;

    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->ensurePgvectorIsAvailable();

            DB::statement(<<<'SQL'
                CREATE TABLE product_embeddings (
                    id BIGSERIAL PRIMARY KEY,
                    product_id BIGINT NOT NULL,
                    embedding public.vector(768) NOT NULL,
                    content_hash VARCHAR(64) NOT NULL,
                    model_version VARCHAR(100) NOT NULL,
                    embedded_at TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                    created_at TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                    updated_at TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                    CONSTRAINT product_embeddings_product_id_unique UNIQUE (product_id),
                    CONSTRAINT product_embeddings_product_id_foreign FOREIGN KEY (product_id)
                        REFERENCES products (id) ON DELETE CASCADE
                )
            SQL);

            return;
        }

        Schema::create('product_embeddings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->text('embedding');
            $table->string('content_hash', 64);
            $table->string('model_version', 100);
            $table->timestamp('embedded_at')->nullable();
            $table->timestamps();

            $table->unique('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_embeddings');
    }

    private function ensurePgvectorIsAvailable(): void
    {
        $extension = DB::selectOne("SELECT 1 AS present FROM pg_extension WHERE extname = 'vector'");
        $type = DB::selectOne("SELECT to_regtype('public.vector') AS type");

        if ($extension === null || $type === null || $type->type === null) {
            throw new RuntimeException(
                'PostgreSQL extension "vector" (pgvector) must already be installed in schema public before creating product_embeddings. '
                .'Install it with a database administrator; this migration will not create extensions.'
            );
        }
    }
};
