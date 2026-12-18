<?php

namespace Tests\Feature\Search;

use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TenantApiTestCase;

class ProductEmbeddingStorageTest extends TenantApiTestCase
{
    public function test_product_embeddings_is_unique_per_product_and_cascades_from_product(): void
    {
        $product = Product::create([
            'name' => 'Chảo chống dính',
            'slug' => 'chao-embedding',
            'base_price' => 100000,
            'is_active' => true,
        ]);

        $row = [
            'product_id' => $product->id,
            'embedding' => json_encode(array_fill(0, 768, 0.01)),
            'content_hash' => str_repeat('a', 64),
            'model_version' => 'embeddinggemma-300m-q4',
            'embedded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('product_embeddings')->insert($row);

        $duplicateRejected = false;

        try {
            DB::table('product_embeddings')->insert($row);
        } catch (QueryException) {
            $duplicateRejected = true;
        }

        $this->assertTrue($duplicateRejected);

        $product->delete();

        $this->assertDatabaseMissing('product_embeddings', ['product_id' => $product->id]);
    }
}
