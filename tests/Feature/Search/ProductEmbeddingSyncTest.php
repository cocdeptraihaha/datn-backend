<?php

namespace Tests\Feature\Search;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\ProductVariant;
use App\Services\Search\EmbeddingService;
use App\Services\Search\ProductEmbeddingService;
use App\Services\Search\ProductSearchDocumentBuilder;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TenantApiTestCase;

class ProductEmbeddingSyncTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'semantic-search' => [
                'enabled' => false,
                'indexing_enabled' => false,
                'url' => 'http://127.0.0.1:8100',
                'model' => 'embeddinggemma-300m-q4',
                'dimensions' => 3,
                'connect_timeout' => 0.1,
                'query_timeout' => 0.5,
                'product_timeout' => 1.0,
                'query_cache_ttl' => 3600,
                'cache_ttl' => 300,
                'candidates' => 50,
                'min_length' => 3,
            ],
        ]);

        Cache::store('array')->flush();
        Http::preventStrayRequests();
    }

    public function test_admin_product_store_queues_embedding_job_on_embeddings_queue(): void
    {
        Queue::fake();
        $this->enableIndexing();
        [$tenant] = $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Chảo chống dính',
            'base_price' => 150000,
            'variants' => [
                ['sku' => 'CHAO-1', 'price' => 150000, 'stock_quantity' => 2],
            ],
        ])->assertCreated();

        $productId = (int) $response->json('data.id');

        Queue::assertPushedOn('embeddings', GenerateProductEmbedding::class, function (GenerateProductEmbedding $job) use ($tenant, $productId): bool {
            return $job->tenantId === (string) $tenant->id
                && $job->productId === $productId
                && $job->force === false;
        });
        Queue::assertPushed(GenerateProductEmbedding::class, 1);
    }

    public function test_description_update_queues_job_while_price_update_does_not(): void
    {
        Queue::fake();
        [$tenant] = $this->actingAsTenantRole('owner');

        $create = $this->postJson($this->adminUrl('admin/products'), [
            'name' => 'Nồi cơm điện',
            'base_price' => 500000,
        ])->assertCreated();

        $productId = (int) $create->json('data.id');
        Queue::assertNothingPushed();

        $this->enableIndexing();

        $this->putJson($this->adminUrl('admin/products/'.$productId), [
            'base_price' => 600000,
        ])->assertOk();
        Queue::assertNothingPushed();

        $this->putJson($this->adminUrl('admin/products/'.$productId), [
            'description' => 'Nồi nấu cơm điện tử 1.8 lít',
        ])->assertOk();

        Queue::assertPushedOn('embeddings', GenerateProductEmbedding::class, function (GenerateProductEmbedding $job) use ($tenant, $productId): bool {
            return $job->tenantId === (string) $tenant->id && $job->productId === $productId;
        });
        Queue::assertPushed(GenerateProductEmbedding::class, 1);
    }

    public function test_variant_price_and_stock_updates_do_not_queue_embedding_jobs(): void
    {
        $this->actingAsTenantRole('owner');
        $product = Product::create([
            'name' => 'Nồi cơm điện',
            'slug' => 'noi-com-gia-kho',
            'base_price' => 500000,
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'NOI-1',
            'price' => 500000,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        $this->enableIndexing();
        Queue::fake();

        $this->putJson($this->adminUrl('admin/products/'.$product->id.'/variants/'.$variant->id), [
            'price' => 620000,
        ])->assertOk();
        $this->putJson($this->adminUrl('admin/products/'.$product->id.'/variants/'.$variant->id), [
            'stock_quantity' => 9,
        ])->assertOk();

        Queue::assertNothingPushed();
        $this->assertSame('620000.00', $variant->fresh()->price);
        $this->assertSame(9, (int) $variant->fresh()->stock_quantity);
    }

    public function test_admin_delete_removes_product_embedding_row(): void
    {
        Queue::fake();
        $this->enableIndexing();
        $this->actingAsTenantRole('owner');

        $product = Product::create([
            'name' => 'Sản phẩm xoá',
            'slug' => 'san-pham-xoa',
            'base_price' => 100000,
            'is_active' => true,
        ]);
        ProductEmbedding::create([
            'product_id' => $product->id,
            'embedding' => json_encode([0.1, 0.2, 0.3]),
            'content_hash' => str_repeat('a', 64),
            'model_version' => 'embeddinggemma-300m-q4',
            'embedded_at' => now(),
        ]);

        $this->deleteJson($this->adminUrl('admin/products/'.$product->id))->assertOk();

        $this->assertDatabaseMissing('product_embeddings', ['product_id' => $product->id]);
    }

    public function test_job_retry_upserts_one_row_and_skips_unchanged_content(): void
    {
        $this->enableIndexing();
        [$tenant] = $this->actingAsTenantRole('owner');

        $product = Product::create([
            'name' => 'Máy xay sinh tố',
            'slug' => 'may-xay-sinh-to',
            'description' => 'Xay sinh tố trái cây',
            'base_price' => 900000,
            'is_active' => true,
        ]);

        $attempts = 0;
        $fake = $this->fakeEmbeddings(function () use (&$attempts): ?array {
            $attempts++;

            return $attempts === 1 ? null : [0.1, 0.2, 0.3];
        });
        $service = app(ProductEmbeddingService::class);
        $job = new GenerateProductEmbedding((string) $tenant->id, (int) $product->id);

        try {
            $job->handle($service);
            $this->fail('The first attempt should fail when embedding inference returns null.');
        } catch (RuntimeException) {
        }

        $this->assertDatabaseMissing('product_embeddings', ['product_id' => $product->id]);

        $job->handle($service);

        $this->assertDatabaseCount('product_embeddings', 1);
        $row = ProductEmbedding::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame([0.1, 0.2, 0.3], json_decode($row->embedding, true));
        $this->assertSame(2, $fake->calls);

        $job->handle($service);

        $this->assertDatabaseCount('product_embeddings', 1);
        $this->assertSame(2, $fake->calls);
    }

    public function test_stale_job_does_not_overwrite_newer_embedding(): void
    {
        $this->enableIndexing();
        [$tenant] = $this->actingAsTenantRole('owner');

        $product = Product::create([
            'name' => 'Bình giữ nhiệt',
            'slug' => 'binh-giu-nhiet',
            'description' => 'Bản cũ',
            'base_price' => 250000,
            'is_active' => true,
        ]);

        $newHash = null;
        $this->fakeEmbeddings(function () use ($product, &$newHash): ?array {
            Product::query()->whereKey($product->id)->update(['description' => 'Bản mới']);
            $fresh = Product::query()->findOrFail($product->id);
            $newHash = app(ProductSearchDocumentBuilder::class)->hash($fresh);

            ProductEmbedding::query()->updateOrCreate(
                ['product_id' => $product->id],
                [
                    'embedding' => json_encode([9.0, 9.0, 9.0]),
                    'content_hash' => $newHash,
                    'model_version' => (string) config('semantic-search.model'),
                    'embedded_at' => now(),
                ],
            );

            return [0.1, 0.2, 0.3];
        });

        (new GenerateProductEmbedding((string) $tenant->id, (int) $product->id))
            ->handle(app(ProductEmbeddingService::class));

        $row = ProductEmbedding::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame($newHash, $row->content_hash);
        $this->assertSame([9, 9, 9], json_decode($row->embedding, true));
        $this->assertSame('Bản mới', Product::query()->findOrFail($product->id)->description);
    }

    public function test_job_never_infers_inline_when_dispatched_on_sync_connection(): void
    {
        $this->enableIndexing();
        [$tenant] = $this->actingAsTenantRole('owner');

        $product = Product::create([
            'name' => 'Chảo chống dính',
            'slug' => 'chao-sync',
            'base_price' => 100000,
            'is_active' => true,
        ]);
        $fake = $this->fakeEmbeddings();

        $job = new GenerateProductEmbedding((string) $tenant->id, (int) $product->id);
        $job->setJob(new SyncJob(app(), '{}', 'sync', 'default'));
        $job->handle(app(ProductEmbeddingService::class));

        $this->assertSame(0, $fake->calls);
        $this->assertDatabaseMissing('product_embeddings', ['product_id' => $product->id]);
    }

    public function test_reindex_dry_run_and_queue_skip_current_rows(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $builder = app(ProductSearchDocumentBuilder::class);

        $current = Product::create(['name' => 'Sản phẩm đã có', 'slug' => 'sp-da-co', 'base_price' => 100000, 'is_active' => true]);
        $missing = Product::create(['name' => 'Sản phẩm thiếu', 'slug' => 'sp-thieu', 'base_price' => 100000, 'is_active' => true]);
        $changed = Product::create(['name' => 'Sản phẩm đổi', 'slug' => 'sp-doi', 'base_price' => 100000, 'is_active' => true]);

        ProductEmbedding::create([
            'product_id' => $current->id,
            'embedding' => json_encode([0.1, 0.2, 0.3]),
            'content_hash' => $builder->hash($current),
            'model_version' => 'embeddinggemma-300m-q4',
            'embedded_at' => now(),
        ]);
        ProductEmbedding::create([
            'product_id' => $changed->id,
            'embedding' => json_encode([0.3, 0.2, 0.1]),
            'content_hash' => str_repeat('b', 64),
            'model_version' => 'embeddinggemma-300m-q4',
            'embedded_at' => now(),
        ]);

        $this->enableIndexing();
        Queue::fake();

        $this->artisan('search:reindex', ['--tenant' => $tenant->id, '--dry-run' => true])
            ->expectsOutputToContain('dry-run: 2 would queue, 1 skipped, 0 failed')
            ->assertSuccessful();
        $this->artisan('search:reindex', ['--tenant' => $tenant->id, '--force' => true, '--dry-run' => true])
            ->expectsOutputToContain('dry-run: 3 would queue, 0 skipped, 0 failed')
            ->assertSuccessful();
        Queue::assertNothingPushed();

        $this->artisan('search:reindex', ['--tenant' => $tenant->id])
            ->expectsOutputToContain(': 2 queued, 1 skipped, 0 failed')
            ->assertSuccessful();

        Queue::assertPushedOn('embeddings', GenerateProductEmbedding::class, fn (GenerateProductEmbedding $job): bool => $job->tenantId === (string) $tenant->id
            && $job->productId === (int) $missing->id
            && $job->force === false);
        Queue::assertPushedOn('embeddings', GenerateProductEmbedding::class, fn (GenerateProductEmbedding $job): bool => $job->tenantId === (string) $tenant->id
            && $job->productId === (int) $changed->id
            && $job->force === false);
        Queue::assertNotPushed(GenerateProductEmbedding::class, fn (GenerateProductEmbedding $job): bool => $job->productId === (int) $current->id);
        Queue::assertPushed(GenerateProductEmbedding::class, 2);
    }

    public function test_database_queue_connection_defaults_to_an_explicit_central_connection(): void
    {
        $connection = config('queue.connections.database.connection');

        $this->assertIsString($connection);
        $this->assertNotSame('', $connection);
        $this->assertNotSame('tenant', $connection);
    }

    public function test_reindex_validates_options_and_refuses_sync_queue(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $this->enableIndexing();

        $this->artisan('search:reindex')
            ->expectsOutputToContain('Specify --tenant')
            ->assertFailed();
        $this->artisan('search:reindex', ['--tenant' => $tenant->id, '--all' => true])
            ->expectsOutputToContain('Use either --tenant or --all')
            ->assertFailed();
        $this->artisan('search:reindex', ['--tenant' => $tenant->id])
            ->expectsOutputToContain('queue connection is synchronous')
            ->assertFailed();
    }

    private function enableIndexing(bool $enabled = true): void
    {
        config(['semantic-search.indexing_enabled' => $enabled]);
    }

    private function fakeEmbeddings(?\Closure $callback = null): EmbeddingService
    {
        $fake = new class extends EmbeddingService
        {
            public int $calls = 0;

            public ?\Closure $callback = null;

            public function embedProduct(string $title, string $content): ?array
            {
                $this->calls++;

                if ($this->callback !== null) {
                    return ($this->callback)($title, $content);
                }

                return [0.1, 0.2, 0.3];
            }
        };

        $fake->callback = $callback;
        $this->app->instance(EmbeddingService::class, $fake);

        return $fake;
    }
}
