<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Tenant;
use App\Services\Search\KeywordProductSearch;
use App\Services\Search\ProductSearchDocumentBuilder;
use App\Services\Search\SearchQueryNormalizer;
use App\Services\Search\SemanticProductSearch;
use App\Tenancy\DatabaseTenancyBootstrapper;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Tests\TestCase;
use Throwable;

class PostgresVectorTest extends TestCase
{
    private const EXPECTED_COLUMNS = [
        'content_hash',
        'created_at',
        'embedded_at',
        'embedding',
        'id',
        'model_version',
        'product_id',
        'updated_at',
    ];

    private ?string $connection = null;

    /** @var array<int, string> */
    private array $tenantSchemas = [];

    private bool $booted = false;

    /** @var array<string, mixed>|null */
    private ?array $originalConfig = null;

    protected function setUp(): void
    {
        if ($this->envValue('SEARCH_PG_TEST') !== '1') {
            $this->markTestSkipped('Opt-in isolated pgvector test: set SEARCH_PG_TEST=1 with a disposable datn_search_test* database.');
        }

        parent::setUp();
        $this->booted = true;

        if (! app()->environment('testing')) {
            throw new RuntimeException('PostgresVectorTest only runs with APP_ENV=testing.');
        }
        if (! extension_loaded('pdo_pgsql')) {
            throw new RuntimeException('PostgresVectorTest requires the pdo_pgsql extension.');
        }

        $host = $this->envValue('SEARCH_PG_HOST') ?? '127.0.0.1';
        $port = (int) ($this->envValue('SEARCH_PG_PORT') ?? '5432');
        $database = $this->envValue('SEARCH_PG_DATABASE') ?? '';
        if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            throw new RuntimeException('PostgresVectorTest only connects to loopback PostgreSQL.');
        }
        if (preg_match('/^datn_search_test(_[a-z0-9]+)?$/', $database) !== 1 || $database === 'postgres') {
            throw new RuntimeException('PostgresVectorTest requires a disposable datn_search_test* database.');
        }

        $this->originalConfig = [
            'database' => config('database'),
            'tenancy' => config('tenancy'),
            'cache.default' => config('cache.default'),
            'queue' => config('queue'),
            'mail.default' => config('mail.default'),
            'session.driver' => config('session.driver'),
            'broadcasting.default' => config('broadcasting.default'),
            'semantic-search' => config('semantic-search'),
        ];

        $this->connection = 'search_pg_test_'.bin2hex(random_bytes(4));
        $connection = [
            'driver' => 'pgsql',
            'url' => null,
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $this->envValue('SEARCH_PG_USERNAME') ?? 'postgres',
            'password' => $this->envValue('SEARCH_PG_PASSWORD') ?? '',
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => $this->envValue('SEARCH_PG_SSLMODE') ?? 'disable',
            'options' => [],
        ];

        config([
            'database.connections.'.$this->connection => $connection,
            'database.default' => $this->connection,
            'tenancy.database.central_connection' => $this->connection,
            'tenancy.database.template_tenant_connection' => $this->connection,
            'tenancy.database.prefix' => 'tenant',
            'tenancy.database.suffix' => '',
            'tenancy.database.schema_check' => 'never',
            'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'session.driver' => 'array',
            'broadcasting.default' => 'null',
            'semantic-search.enabled' => false,
            'semantic-search.model' => 'embeddinggemma-300m-q4',
            'semantic-search.dimensions' => 768,
        ]);
        DB::purge($this->connection);
        DB::setDefaultConnection($this->connection);

        $conn = DB::connection($this->connection);
        $connectedDatabase = (string) $conn->selectOne('SELECT current_database() AS db')->db;
        if ($connectedDatabase !== $database) {
            throw new RuntimeException('Unexpected PostgreSQL database connection.');
        }

        $extension = $conn->selectOne(
            "SELECT e.extversion AS version, n.nspname AS namespace
             FROM pg_extension e
             JOIN pg_namespace n ON n.oid = e.extnamespace
             WHERE e.extname = 'vector'"
        );
        if ($extension === null) {
            throw new RuntimeException('pgvector extension must be installed in the disposable test database before tests run.');
        }
        $this->assertSame('public', $extension->namespace, 'pgvector must be installed in the public schema.');

        $this->artisanOrFail('migrate:fresh', ['--database' => $this->connection, '--force' => true], 'Central fresh migration');
    }

    protected function tearDown(): void
    {
        if (! $this->booted) {
            return;
        }

        $errors = [];
        try {
            if (app()->bound('tenancy') && tenancy()->initialized) {
                tenancy()->end();
            }
            DB::purge('tenant');

            if ($this->connection !== null) {
                $conn = DB::connection($this->connection);
                foreach ($this->tenantSchemas as $schema) {
                    if (preg_match('/^tenant[a-z0-9_]+$/', $schema) !== 1) {
                        throw new RuntimeException('Refusing to drop an unexpected tenant schema name.');
                    }
                    $conn->statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
                }
            }
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            DB::purge('tenant');
            if ($this->connection !== null) {
                DB::purge($this->connection);
            }
            if ($this->originalConfig !== null) {
                $snapshot = $this->originalConfig;
                $this->originalConfig = null;
                config($snapshot);
                Queue::createPayloadUsing(null);
                try {
                    DB::setDefaultConnection((string) config('database.default'));
                } catch (Throwable) {
                }
            }
        } finally {
            $this->connection = null;
            $this->tenantSchemas = [];
            $this->booted = false;
            parent::tearDown();
        }

        if ($errors !== []) {
            throw new RuntimeException('PostgresVectorTest cleanup failed: '.implode('; ', $errors));
        }
    }

    public function test_migration_and_vector_retrieval_are_isolated_across_two_tenant_schemas(): void
    {
        $tenantA = $this->createTenant('searcha', 'searcha.localhost');
        $tenantB = $this->createTenant('searchb', 'searchb.localhost');

        $this->assertSame('tenantsearcha', $tenantA->database()->getName());
        $this->assertSame('tenantsearchb', $tenantB->database()->getName());
        $this->assertNotSame($tenantA->database()->getName(), $tenantB->database()->getName());

        $near = $this->unitVector(0);
        $far = $this->unitVector(1);
        $query = $this->unitVector(0);
        $queryLiteral = $this->vectorLiteral($query);

        $tenantA->run(function () use ($near, $far, $queryLiteral): void {
            $this->assertSame('tenantsearcha', DB::selectOne('SELECT current_schema() AS schema')->schema);
            $this->assertProductEmbeddingSchema();

            $this->seedProduct(910001, 'Synthetic A near', 'synthetic-a-near');
            $this->seedProduct(910002, 'Synthetic A far', 'synthetic-a-far');
            $this->insertEmbedding(910001, $near, hash('sha256', 'synthetic-a-near'));
            $this->insertEmbedding(910002, $far, hash('sha256', 'synthetic-a-far'));

            $duplicateBlocked = false;
            try {
                $this->insertEmbedding(910001, $far, hash('sha256', 'duplicate'));
            } catch (QueryException) {
                $duplicateBlocked = true;
            }
            $this->assertTrue($duplicateBlocked, 'product_id must be unique within a tenant schema.');

            $rows = $this->cosineRows($queryLiteral);
            $this->assertSame([910001, 910002], array_map(static fn ($row) => (int) $row->product_id, $rows));
            $this->assertGreaterThan((float) $rows[1]->similarity, (float) $rows[0]->similarity);

            DB::table('products')->where('id', 910002)->delete();
            $this->assertSame(0, DB::table('product_embeddings')->where('product_id', 910002)->count());
            $this->assertSame(1, DB::table('product_embeddings')->count());
        });

        $tenantB->run(function () use ($near, $queryLiteral): void {
            $this->assertSame('tenantsearchb', DB::selectOne('SELECT current_schema() AS schema')->schema);
            $this->assertProductEmbeddingSchema();

            $this->seedProduct(920001, 'Synthetic B', 'synthetic-b');
            $this->insertEmbedding(920001, $near, hash('sha256', 'synthetic-b'));

            $rows = $this->cosineRows($queryLiteral);
            $this->assertSame([920001], array_map(static fn ($row) => (int) $row->product_id, $rows));
            $this->assertNotContains(910001, array_map(static fn ($row) => (int) $row->product_id, $rows));
        });
    }

    public function test_database_queue_roundtrip_stores_jobs_centrally_and_writes_only_the_tenant_vector(): void
    {
        $this->configureDatabaseQueue();

        $vectorA = $this->unitVector(0);
        $vectorB = $this->unitVector(1);
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/product' => Http::sequence()
                ->push([
                    'embedding' => $vectorA,
                    'dimensions' => 768,
                    'model' => 'embeddinggemma-300m-q4',
                ])
                ->push([
                    'embedding' => $vectorB,
                    'dimensions' => 768,
                    'model' => 'embeddinggemma-300m-q4',
                ]),
        ]);

        $tenantA = $this->createTenant('searchq', 'searchq.localhost');
        $tenantB = $this->createTenant('searchr', 'searchr.localhost');
        $sharedProductId = 930001;

        config(['semantic-search.indexing_enabled' => false]);
        $tenantB->run(function () use ($sharedProductId): void {
            $this->seedProduct($sharedProductId, 'Sản phẩm B', 'san-pham-b', [
                'brand' => 'ShopB',
                'description' => 'Mô tả khác B',
            ]);
        });
        config(['semantic-search.indexing_enabled' => true]);

        $expectedHashA = null;
        $expectedDocumentA = null;
        $expectedHashB = null;
        $expectedDocumentB = null;
        $tenantA->run(function () use (&$expectedHashA, &$expectedDocumentA, $sharedProductId, $tenantA): void {
            $this->seedProduct($sharedProductId, 'Chảo chống dính đá mây', 'chao-db-queue', [
                'brand' => 'Sunhouse',
                'description' => 'Dụng cụ chiên trứng, rán cá',
            ]);

            $product = Product::query()->findOrFail($sharedProductId);
            $builder = app(ProductSearchDocumentBuilder::class);
            $expectedDocumentA = $builder->build($product);
            $expectedHashA = $builder->hash($product);

            $jobs = DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->get();
            $this->assertCount(1, $jobs, 'Tenant dispatch must store the job in the central database.');
            $payload = json_decode((string) $jobs->first()->payload, true);
            $this->assertIsArray($payload);
            $this->assertSame(GenerateProductEmbedding::class, $payload['displayName']);
            $this->assertSame($tenantA->id, $payload['tenant_id'] ?? null);

            $tenantJobs = DB::connection($this->connection)->selectOne(
                "SELECT COUNT(*) AS total FROM information_schema.tables
                 WHERE table_schema = 'tenantsearchq' AND table_name = 'jobs'"
            );
            $this->assertSame(0, (int) $tenantJobs->total);
        });

        $tenantB->run(function () use (&$expectedHashB, &$expectedDocumentB, $sharedProductId): void {
            $product = Product::query()->findOrFail($sharedProductId);
            $product->update(['description' => 'Dụng cụ nhà bếp B']);

            $fresh = Product::query()->findOrFail($sharedProductId);
            $builder = app(ProductSearchDocumentBuilder::class);
            $expectedDocumentB = $builder->build($fresh);
            $expectedHashB = $builder->hash($fresh);
        });
        $jobs = DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->orderBy('id')->get();
        $this->assertCount(2, $jobs, 'Both tenant dispatches must store jobs in the central database.');
        $payloadTenantIds = $jobs->map(
            static fn ($job): ?string => json_decode((string) $job->payload, true)['tenant_id'] ?? null,
        )->all();
        $this->assertSame([$tenantA->id, $tenantB->id], $payloadTenantIds);
        $this->assertNotSame($expectedDocumentA, $expectedDocumentB);
        $this->assertNotSame($expectedHashA, $expectedHashB);

        $tenantBJobs = DB::connection($this->connection)->selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.tables
             WHERE table_schema = 'tenantsearchr' AND table_name = 'jobs'"
        );
        $this->assertSame(0, (int) $tenantBJobs->total);

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());

        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(1, DB::connection($this->connection)->table('jobs')->count());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());
        $remainingJob = DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->first();
        $this->assertNotNull($remainingJob);
        $this->assertSame($tenantB->id, json_decode((string) $remainingJob->payload, true)['tenant_id'] ?? null);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($expectedDocumentA): bool {
            $normalized = preg_replace('/[\s\x{00A0}]+/u', ' ', trim((string) $expectedDocumentA)) ?? '';

            return $request->url() === 'http://127.0.0.1:8100/embed/product'
                && $request['title'] === 'Chảo chống dính đá mây'
                && $request['text'] === trim($normalized);
        });
        $tenantA->run(function () use ($vectorA, $vectorB, $expectedHashA, $sharedProductId): void {
            $row = ProductEmbedding::query()->where('product_id', $sharedProductId)->firstOrFail();
            $this->assertSame($expectedHashA, $row->content_hash);
            $this->assertSame('embeddinggemma-300m-q4', $row->model_version);
            $this->assertNotNull($row->embedded_at);

            $rows = app(SemanticProductSearch::class)->search($vectorA);
            $this->assertNotEmpty($rows);
            $this->assertSame($sharedProductId, (int) $rows[0]['product_id']);
            $this->assertGreaterThan(0.999, (float) $rows[0]['similarity']);

            $foreignRows = app(SemanticProductSearch::class)->search($vectorB);
            $this->assertNotEmpty($foreignRows);
            $this->assertSame($sharedProductId, (int) $foreignRows[0]['product_id']);
            $this->assertLessThan(0.001, (float) $foreignRows[0]['similarity']);
        });

        $tenantB->run(function () use ($vectorA, $sharedProductId): void {
            $this->assertSame(0, ProductEmbedding::query()->count());
            $product = Product::query()->findOrFail($sharedProductId);
            $this->assertSame('Sản phẩm B', $product->name);
            $this->assertSame('Dụng cụ nhà bếp B', $product->description);
            $this->assertSame([], app(SemanticProductSearch::class)->search($vectorA));
        });
        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(0, DB::connection($this->connection)->table('jobs')->count());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($expectedDocumentB): bool {
            $normalized = preg_replace('/[\s\x{00A0}]+/u', ' ', trim((string) $expectedDocumentB)) ?? '';

            return $request->url() === 'http://127.0.0.1:8100/embed/product'
                && $request['title'] === 'Sản phẩm B'
                && $request['text'] === trim($normalized);
        });

        $tenantA->run(function () use ($vectorA, $vectorB, $expectedHashA, $sharedProductId): void {
            $row = ProductEmbedding::query()->where('product_id', $sharedProductId)->firstOrFail();
            $this->assertSame($expectedHashA, $row->content_hash);

            $rows = app(SemanticProductSearch::class)->search($vectorA);
            $this->assertNotEmpty($rows);
            $this->assertSame($sharedProductId, (int) $rows[0]['product_id']);
            $this->assertGreaterThan(0.999, (float) $rows[0]['similarity']);

            $otherRows = app(SemanticProductSearch::class)->search($vectorB);
            $this->assertNotEmpty($otherRows);
            $this->assertSame($sharedProductId, (int) $otherRows[0]['product_id']);
            $this->assertLessThan(0.001, (float) $otherRows[0]['similarity']);
        });
        $tenantB->run(function () use ($vectorA, $vectorB, $expectedHashB, $sharedProductId): void {
            $this->assertSame(1, ProductEmbedding::query()->count());
            $row = ProductEmbedding::query()->where('product_id', $sharedProductId)->firstOrFail();
            $this->assertSame($expectedHashB, $row->content_hash);
            $this->assertSame('embeddinggemma-300m-q4', $row->model_version);
            $this->assertNotNull($row->embedded_at);

            $rows = app(SemanticProductSearch::class)->search($vectorB);
            $this->assertNotEmpty($rows);
            $this->assertSame($sharedProductId, (int) $rows[0]['product_id']);
            $this->assertGreaterThan(0.999, (float) $rows[0]['similarity']);

            $foreignRows = app(SemanticProductSearch::class)->search($vectorA);
            $this->assertNotEmpty($foreignRows);
            $this->assertSame($sharedProductId, (int) $foreignRows[0]['product_id']);
            $this->assertLessThan(0.001, (float) $foreignRows[0]['similarity']);
        });

        $tenantA->run(function () use ($sharedProductId): void {
            Product::query()->whereKey($sharedProductId)->delete();
            $this->assertSame(0, ProductEmbedding::query()->count());
            $this->assertSame(0, Product::query()->whereKey($sharedProductId)->count());
        });

        $tenantB->run(function () use ($vectorB, $expectedHashB, $sharedProductId): void {
            $this->assertSame(1, Product::query()->whereKey($sharedProductId)->count());
            $this->assertSame(1, ProductEmbedding::query()->count());
            $row = ProductEmbedding::query()->where('product_id', $sharedProductId)->firstOrFail();
            $this->assertSame($expectedHashB, $row->content_hash);

            $rows = app(SemanticProductSearch::class)->search($vectorB);
            $this->assertNotEmpty($rows);
            $this->assertSame($sharedProductId, (int) $rows[0]['product_id']);
            $this->assertGreaterThan(0.999, (float) $rows[0]['similarity']);
        });
    }

    public function test_reindex_command_queues_embeddings_on_the_central_database(): void
    {
        $this->configureDatabaseQueue();
        $vector = $this->unitVector(0);
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/product' => fn () => Http::response([
                'embedding' => $vector,
                'dimensions' => 768,
                'model' => 'embeddinggemma-300m-q4',
            ]),
        ]);

        $tenant = $this->createTenant('searchidx', 'searchidx.localhost');
        $tenant->run(function (): void {
            $this->seedProduct(930301, 'Nồi cơm điện', 'noi-com-reindex', ['description' => 'Nấu cơm']);
            DB::connection($this->connection)->table('jobs')->delete();
        });

        config(['semantic-search.indexing_enabled' => true]);
        $exitCode = Artisan::call('search:reindex', ['--tenant' => 'searchidx', '--force' => true]);

        $this->assertSame(0, $exitCode, trim(Artisan::output()));
        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $jobs = DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->get();
        $this->assertCount(1, $jobs);
        $payload = json_decode((string) $jobs->first()->payload, true);
        $this->assertSame(GenerateProductEmbedding::class, $payload['displayName']);
        $this->assertSame('searchidx', $payload['tenant_id'] ?? null);

        $tenantJobs = DB::connection($this->connection)->selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.tables
             WHERE table_schema = 'tenantsearchidx' AND table_name = 'jobs'"
        );
        $this->assertSame(0, (int) $tenantJobs->total);

        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(0, DB::connection($this->connection)->table('jobs')->count());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());

        $tenant->run(function () use ($vector): void {
            $row = ProductEmbedding::query()->where('product_id', 930301)->firstOrFail();
            $this->assertSame('embeddinggemma-300m-q4', $row->model_version);
            $rows = app(SemanticProductSearch::class)->search($vector);
            $this->assertSame(930301, (int) ($rows[0]['product_id'] ?? 0));
            $this->assertGreaterThan(0.999, (float) ($rows[0]['similarity'] ?? 0.0));
        });
    }

    public function test_database_queue_retries_failed_embedding_and_keeps_one_clean_row(): void
    {
        $this->configureDatabaseQueue();
        $vector = $this->unitVector(2);
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/product' => Http::sequence()
                ->push(['error' => 'busy'], 503)
                ->push([
                    'embedding' => $vector,
                    'dimensions' => 768,
                    'model' => 'embeddinggemma-300m-q4',
                ]),
        ]);

        $tenant = $this->createTenant('searchretry', 'searchretry.localhost');
        $expectedHash = null;

        $tenant->run(function () use (&$expectedHash): void {
            $this->seedProduct(930401, 'Bình giữ nhiệt', 'binh-giu-nhiet-retry', ['description' => 'Giữ nóng lạnh']);
            $expectedHash = app(ProductSearchDocumentBuilder::class)->hash(Product::query()->findOrFail(930401));
            $this->assertSame(1, DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->count());
        });

        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());
        $jobRow = DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->first();
        $this->assertNotNull($jobRow);
        $this->assertSame(1, (int) $jobRow->attempts);
        $this->assertNull($jobRow->reserved_at);
        Http::assertSentCount(1);

        $tenant->run(function (): void {
            $this->assertSame(0, ProductEmbedding::query()->count());
        });

        DB::connection($this->connection)->table('jobs')->where('id', $jobRow->id)->update([
            'available_at' => now()->subSecond()->timestamp,
        ]);

        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(0, DB::connection($this->connection)->table('jobs')->count());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());
        Http::assertSentCount(2);

        $tenant->run(function () use ($vector, $expectedHash): void {
            $this->assertSame(1, ProductEmbedding::query()->count());
            $row = ProductEmbedding::query()->where('product_id', 930401)->firstOrFail();
            $this->assertSame($expectedHash, $row->content_hash);
            $this->assertSame('embeddinggemma-300m-q4', $row->model_version);
            $rows = app(SemanticProductSearch::class)->search($vector);
            $this->assertSame(930401, (int) ($rows[0]['product_id'] ?? 0));
            $this->assertGreaterThan(0.999, (float) ($rows[0]['similarity'] ?? 0.0));
        });
    }

    public function test_database_queue_stale_job_does_not_overwrite_newer_tenant_embedding(): void
    {
        $this->configureDatabaseQueue();
        $oldVector = $this->unitVector(0);
        $newVector = $this->unitVector(1);
        $newHash = null;

        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/product' => function () use ($oldVector, $newVector, &$newHash) {
                Product::query()->whereKey(930501)->update(['description' => 'Bản mới']);
                $fresh = Product::query()->findOrFail(930501);
                $newHash = app(ProductSearchDocumentBuilder::class)->hash($fresh);

                $now = now();
                DB::statement(
                    'INSERT INTO product_embeddings (product_id, embedding, content_hash, model_version, embedded_at, created_at, updated_at)
                     VALUES (?, CAST(? AS public.vector), ?, ?, ?, ?, ?)
                     ON CONFLICT (product_id) DO UPDATE SET
                        embedding = EXCLUDED.embedding,
                        content_hash = EXCLUDED.content_hash,
                        model_version = EXCLUDED.model_version,
                        embedded_at = EXCLUDED.embedded_at,
                        updated_at = EXCLUDED.updated_at',
                    [
                        930501,
                        json_encode($newVector, JSON_PRESERVE_ZERO_FRACTION),
                        $newHash,
                        'embeddinggemma-300m-q4',
                        $now,
                        $now,
                        $now,
                    ],
                );

                return Http::response([
                    'embedding' => $oldVector,
                    'dimensions' => 768,
                    'model' => 'embeddinggemma-300m-q4',
                ]);
            },
        ]);

        $tenant = $this->createTenant('searchstale', 'searchstale.localhost');

        $tenant->run(function (): void {
            $this->seedProduct(930501, 'Bình giữ nhiệt', 'binh-giu-nhiet-stale', ['description' => 'Bản cũ']);
            $this->assertSame(1, DB::connection($this->connection)->table('jobs')->where('queue', 'embeddings')->count());
        });

        $this->runCentralWorker();

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame($this->connection, DB::getDefaultConnection());
        $this->assertSame(0, DB::connection($this->connection)->table('jobs')->count());
        $this->assertSame(0, DB::connection($this->connection)->table('failed_jobs')->count());
        Http::assertSentCount(1);

        $tenant->run(function () use ($newVector, &$newHash): void {
            $this->assertSame('Bản mới', Product::query()->findOrFail(930501)->description);
            $this->assertNotNull($newHash);
            $row = ProductEmbedding::query()->where('product_id', 930501)->firstOrFail();
            $this->assertSame($newHash, $row->content_hash);
            $rows = app(SemanticProductSearch::class)->search($newVector);
            $this->assertSame(930501, (int) ($rows[0]['product_id'] ?? 0));
            $this->assertGreaterThan(0.999, (float) ($rows[0]['similarity'] ?? 0.0));
        });
    }

    private function configureDatabaseQueue(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => $this->connection,
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
            'queue.connections.database.retry_after' => 90,
            'queue.connections.database.after_commit' => false,
            'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class, QueueTenancyBootstrapper::class],
            'semantic-search.enabled' => false,
            'semantic-search.indexing_enabled' => true,
            'semantic-search.url' => 'http://127.0.0.1:8100',
            'semantic-search.model' => 'embeddinggemma-300m-q4',
            'semantic-search.dimensions' => 768,
            'semantic-search.connect_timeout' => 0.5,
            'semantic-search.query_timeout' => 0.5,
            'semantic-search.product_timeout' => 1.0,
            'semantic-search.query_cache_ttl' => 3600,
            'semantic-search.cache_ttl' => 300,
            'semantic-search.candidates' => 50,
            'semantic-search.min_length' => 3,
        ]);

        Cache::store('array')->flush();
    }

    private function runCentralWorker(): void
    {
        $exitCode = Artisan::call('queue:work', [
            '--once' => true,
            '--queue' => 'embeddings',
            '--tries' => 3,
            '--sleep' => 0,
            '--timeout' => 30,
        ]);

        $this->assertSame(0, $exitCode, trim(Artisan::output()));
    }

    private function createTenant(string $id, string $domain): Tenant
    {
        $tenant = Event::fakeFor(fn () => Tenant::create(['id' => $id, 'status' => 'active']));
        app()->call([new CreateDatabase($tenant), 'handle']);
        $tenant->domains()->create(['domain' => $domain]);
        $this->tenantSchemas[] = $tenant->database()->getName();
        $this->artisanOrFail('tenants:migrate', ['--tenants' => [$tenant->id]], 'Tenant migration for '.$id);

        return $tenant->fresh();
    }

    private function assertProductEmbeddingSchema(): void
    {
        $columns = collect(DB::select(
            "SELECT column_name FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = 'product_embeddings'"
        ))->pluck('column_name')->sort()->values()->all();
        $this->assertSame(self::EXPECTED_COLUMNS, $columns);

        $type = DB::selectOne(
            "SELECT tn.nspname AS type_schema, format_type(a.atttypid, a.atttypmod) AS type_name
             FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid
             JOIN pg_namespace cn ON cn.oid = c.relnamespace
             JOIN pg_type t ON t.oid = a.atttypid
             JOIN pg_namespace tn ON tn.oid = t.typnamespace
             WHERE cn.nspname = current_schema()
               AND c.relname = 'product_embeddings'
               AND a.attname = 'embedding'
               AND NOT a.attisdropped"
        );
        $this->assertSame('public', $type->type_schema);
        $this->assertMatchesRegularExpression('/^(?:public\.)?vector\(768\)$/', (string) $type->type_name);
    }

    public function test_search_services_isolate_tenants_and_match_accentless_keywords(): void
    {
        $tenantA = $this->createTenant('searcha', 'searcha.localhost');
        $tenantB = $this->createTenant('searchb', 'searchb.localhost');

        $near = $this->unitVector(0);
        $far = $this->unitVector(1);

        $tenantA->run(function () use ($near, $far): void {
            $parent = Category::create(['name' => 'Shared collection', 'slug' => 'shared-collection']);
            $child = Category::create(['name' => 'Cookware', 'slug' => 'cookware', 'parent_id' => $parent->id]);
            $grandchild = Category::create(['name' => 'Pans', 'slug' => 'pans', 'parent_id' => $child->id]);
            $this->seedProduct(910001, 'Chảo chống dính đá mây', 'chao-chong-dinh', ['brand' => 'Sunhouse', 'category_id' => $grandchild->id]);
            $this->seedProduct(910002, 'Bình giữ nhiệt', 'binh-giu-nhiet');
            $this->seedProduct(910003, 'Sản phẩm ẩn', 'san-pham-an', ['is_active' => false, 'category_id' => $child->id]);
            $this->insertEmbedding(910001, $near, hash('sha256', 'chao-chong-dinh'));
            $this->insertEmbedding(910002, $far, hash('sha256', 'binh-giu-nhiet'));
            $this->insertEmbedding(910003, $near, hash('sha256', 'san-pham-an'));
        });

        $tenantB->run(function () use ($near): void {
            $parent = Category::create(['name' => 'Shared collection', 'slug' => 'shared-collection']);
            $child = Category::create(['name' => 'Category B', 'slug' => 'category-b', 'parent_id' => $parent->id]);
            $this->seedProduct(920001, 'Sản phẩm riêng B', 'san-pham-rieng-b', ['brand' => 'ShopB', 'category_id' => $child->id]);
            $this->insertEmbedding(920001, $near, hash('sha256', 'san-pham-rieng-b'));
        });

        $tenantA->run(function () use ($near): void {
            $semanticRows = app(SemanticProductSearch::class)->search($near);
            $semanticIds = array_map(static fn (array $row): int => (int) $row['product_id'], $semanticRows);
            $this->assertSame([910001, 910002], $semanticIds);
            $this->assertNotContains(920001, $semanticIds);
            $this->assertGreaterThan((float) $semanticRows[1]['similarity'], (float) $semanticRows[0]['similarity']);

            $normalizer = app(SearchQueryNormalizer::class);
            $keyword = app(KeywordProductSearch::class);
            $accentless = $keyword->search($normalizer->normalize('chao chong dinh'));
            $this->assertContains(910001, $accentless['ids']);
            $this->assertNotContains(910002, $accentless['ids']);
            $this->assertNotContains(910003, $accentless['ids']);

            $parentId = Category::query()->where('slug', 'shared-collection')->value('id');
            $filteredSemantic = app(SemanticProductSearch::class)->search($near, ['category_id' => $parentId]);
            $this->assertSame([910001], array_column($filteredSemantic, 'product_id'));
            $filteredKeyword = $keyword->search($normalizer->normalize('chao chong dinh'), ['category_id' => $parentId]);
            $this->assertSame([910001], $filteredKeyword['ids']);

            $foreign = $keyword->search($normalizer->normalize('Sản phẩm riêng B'));
            $this->assertSame([], $foreign['ids']);
        });

        $tenantB->run(function () use ($near): void {
            $semanticRows = app(SemanticProductSearch::class)->search($near);
            $semanticIds = array_map(static fn (array $row): int => (int) $row['product_id'], $semanticRows);
            $this->assertSame([920001], $semanticIds);
            $this->assertNotContains(910001, $semanticIds);
            $this->assertNotContains(910002, $semanticIds);

            $normalizer = app(SearchQueryNormalizer::class);
            $keyword = app(KeywordProductSearch::class);
            $accentless = $keyword->search($normalizer->normalize('chao chong dinh'));
            $this->assertSame([], $accentless['ids']);
            $foreign = $keyword->search($normalizer->normalize('Chảo chống dính đá mây'));
            $this->assertSame([], $foreign['ids']);

            $parentId = Category::query()->where('slug', 'shared-collection')->value('id');
            $filteredSemantic = app(SemanticProductSearch::class)->search($near, ['category_id' => $parentId]);
            $this->assertSame([920001], array_column($filteredSemantic, 'product_id'));
            $filteredKeyword = $keyword->search($normalizer->normalize('san pham rieng b'), ['category_id' => $parentId]);
            $this->assertSame([920001], $filteredKeyword['ids']);
        });
    }

    private function seedProduct(int $id, string $name, string $slug, array $attributes = []): void
    {
        $product = new Product(array_merge([
            'name' => $name,
            'slug' => $slug,
            'base_price' => 100000,
            'is_active' => true,
        ], $attributes));
        $product->id = $id;
        $product->save();
    }

    /**
     * @param  array<int, float>  $vector
     */
    private function insertEmbedding(int $productId, array $vector, string $hash): void
    {
        $now = now()->toDateTimeString();
        DB::insert(
            'INSERT INTO product_embeddings (product_id, embedding, content_hash, model_version, embedded_at, created_at, updated_at)
             VALUES (?, CAST(? AS public.vector), ?, ?, ?, ?, ?)',
            [
                $productId,
                $this->vectorLiteral($vector),
                $hash,
                (string) config('semantic-search.model', 'embeddinggemma-300m-q4'),
                $now,
                $now,
                $now,
            ]
        );
    }

    /**
     * @return array<int, object{product_id: int|string, similarity: float|string}>
     */
    private function cosineRows(string $queryLiteral): array
    {
        return DB::select(
            'SELECT product_id, 1 - (embedding OPERATOR(public.<=>) CAST(? AS public.vector)) AS similarity
             FROM product_embeddings
             ORDER BY embedding OPERATOR(public.<=>) CAST(? AS public.vector) ASC
             LIMIT 5',
            [$queryLiteral, $queryLiteral]
        );
    }

    /**
     * @return array<int, float>
     */
    private function unitVector(int $axis): array
    {
        $vector = array_fill(0, 768, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }

    /**
     * @param  array<int, float>  $vector
     */
    private function vectorLiteral(array $vector): string
    {
        return '['.implode(',', array_map(static fn (float $value): string => sprintf('%.6F', $value), $vector)).']';
    }

    private function artisanOrFail(string $command, array $parameters, string $context): void
    {
        try {
            $exitCode = Artisan::call($command, $parameters);
        } catch (Throwable $exception) {
            throw new RuntimeException($context.' threw: '.$exception->getMessage(), 0, $exception);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException($context.' failed (exit '.$exitCode.'): '.trim(Artisan::output()));
        }
    }

    private function envValue(string $name): ?string
    {
        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
