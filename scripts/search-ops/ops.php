<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Tenant;
use App\Services\Search\EmbeddingService;
use App\Services\Search\ProductSearchDocumentBuilder;
use App\Services\Search\ProductSearchService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

const QA_TENANT_IDENTIFIER = 'nep-nha-qa17';
const EMBEDDINGS_QUEUE = 'embeddings';

function opsFail(string $code, int $exitCode = 1): never
{
    fwrite(STDERR, 'error='.$code."\n");
    exit($exitCode);
}

function opsLine(string $key, mixed $value): void
{
    if (is_bool($value)) {
        $value = $value ? 'yes' : 'no';
    }

    if ($value === null) {
        $value = 'unknown';
    }

    $text = is_scalar($value) ? (string) $value : 'unknown';
    $text = str_replace(["\r", "\n"], ' ', $text);

    echo $key.'='.$text."\n";
}

function opsToken(mixed $value, string $fallback = 'unknown'): string
{
    $text = is_scalar($value) ? trim((string) $value) : '';

    if ($text === '' || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $text) !== 1) {
        return $fallback;
    }

    return $text;
}

function opsBoolParam(mixed $value, bool $fallback = false): bool
{
    if ($value === null || $value === '') {
        return $fallback;
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

function opsEndTenancy(): void
{
    try {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }
    } catch (Throwable) {
        // Best effort cleanup; callers report only safe status codes.
    }
}

function opsInitializeTenant(Tenant $tenant): void
{
    opsEndTenancy();
    tenancy()->initialize($tenant);
}

/**
 * @return array{search: bool, indexing: bool}
 */
function opsFlags(): array
{
    $search = opsBoolParam(config('semantic-search.enabled', false));
    $indexingRaw = config('semantic-search.indexing_enabled');

    return [
        'search' => $search,
        'indexing' => $indexingRaw === null ? $search : opsBoolParam($indexingRaw),
    ];
}

function opsOutputFlags(): void
{
    $flags = opsFlags();
    opsLine('semantic_search_enabled', $flags['search']);
    opsLine('semantic_indexing_enabled', $flags['indexing']);
}

/**
 * @return array{available: bool, status: string, model: string, dimensions: mixed, error: string}
 */
function opsHealth(): array
{
    try {
        $result = app(EmbeddingService::class)->health();
    } catch (Throwable) {
        return [
            'available' => false,
            'status' => 'exception',
            'model' => 'unknown',
            'dimensions' => 'unknown',
            'error' => 'exception',
        ];
    }

    return [
        'available' => ($result['available'] ?? false) === true,
        'status' => opsToken($result['status'] ?? 'unknown'),
        'model' => opsToken($result['model'] ?? 'unknown'),
        'dimensions' => is_numeric($result['dimensions'] ?? null) ? (int) $result['dimensions'] : 'unknown',
        'error' => opsToken($result['error'] ?? 'none'),
    ];
}

function opsOutputHealth(array $health): void
{
    opsLine('embedding_health', $health['available'] ? 'ok' : 'fail');
    opsLine('embedding_status', $health['status']);
    opsLine('embedding_model', $health['model']);
    opsLine('embedding_dimensions', $health['dimensions']);
    opsLine('embedding_error', $health['error']);
}

/**
 * @return array{driver: string, extension: bool, public_vector: bool}
 */
function opsVectorState(): array
{
    opsEndTenancy();
    $state = [
        'driver' => 'unknown',
        'extension' => false,
        'public_vector' => false,
    ];

    try {
        $connection = DB::connection();
        $state['driver'] = opsToken($connection->getDriverName());

        if ($state['driver'] !== 'pgsql') {
            return $state;
        }

        $extension = $connection->selectOne(
            "SELECT e.extversion AS installed_version, n.nspname AS namespace
             FROM pg_extension e
             INNER JOIN pg_namespace n ON n.oid = e.extnamespace
             WHERE e.extname = 'vector'"
        );

        if ($extension !== null
            && opsToken($extension->installed_version ?? null) !== 'unknown'
            && ($extension->namespace ?? null) === 'public') {
            $state['extension'] = true;
        }

        $type = $connection->selectOne("SELECT to_regtype('public.vector') AS type_name");
        $cast = $connection->selectOne('SELECT (NULL::public.vector) IS NULL AS cast_ok');

        $state['public_vector'] = $type !== null
            && ($type->type_name ?? null) !== null
            && $cast !== null
            && (bool) ($cast->cast_ok ?? false);
    } catch (Throwable) {
        $state['extension'] = false;
        $state['public_vector'] = false;
    }

    return $state;
}

function opsOutputVectorState(array $state): void
{
    opsLine('db_driver', $state['driver']);
    opsLine('vector_extension', $state['extension'] ? 'ok' : 'fail');
    opsLine('public_vector_type', $state['public_vector'] ? 'ok' : 'fail');
}

/**
 * Checks the tenant table exists with the expected embedding column.
 *
 * @return array{exists: bool, vector_ok: bool}
 */
function opsCurrentTenantEmbeddingTable(): array
{
    $connection = DB::connection();

    if ($connection->getDriverName() === 'pgsql') {
        $schemaRow = $connection->selectOne('SELECT current_schema() AS schema_name');

        if ($schemaRow === null || ! is_string($schemaRow->schema_name ?? null) || $schemaRow->schema_name === '') {
            return ['exists' => false, 'vector_ok' => false];
        }

        $column = $connection->selectOne(
            'SELECT udt_schema, udt_name
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = ?',
            [$schemaRow->schema_name, 'product_embeddings', 'embedding']
        );

        if ($column === null) {
            return ['exists' => $connection->getSchemaBuilder()->hasTable('product_embeddings'), 'vector_ok' => false];
        }

        return [
            'exists' => true,
            'vector_ok' => ($column->udt_schema ?? null) === 'public' && ($column->udt_name ?? null) === 'vector',
        ];
    }

    $exists = $connection->getSchemaBuilder()->hasTable('product_embeddings');

    return ['exists' => $exists, 'vector_ok' => $exists];
}

/**
 * @return array{total: int, migrated: int, missing: int}
 */
function opsTenantMigrationReport(): array
{
    $total = 0;
    $migrated = 0;
    $missing = 0;

    foreach (Tenant::query()->orderBy('id')->get()->all() as $tenant) {
        $total++;

        try {
            opsInitializeTenant($tenant);
            $table = opsCurrentTenantEmbeddingTable();

            if ($table['exists'] && $table['vector_ok']) {
                $migrated++;
            } else {
                $missing++;
            }
        } catch (Throwable) {
            $missing++;
        } finally {
            opsEndTenancy();
        }
    }

    return ['total' => $total, 'migrated' => $migrated, 'missing' => $missing];
}

function opsOutputTenantMigrations(array $report): void
{
    opsLine('tenants_total', $report['total']);
    opsLine('tenants_migrated', $report['migrated']);
    opsLine('tenants_missing_table', $report['missing']);
}

/**
 * @return array{
 *   queue_connection: string,
 *   queue_driver: string,
 *   queue_jobs_table: string,
 *   queue_failed_table: string,
 *   queue_embeddings_backlog: mixed,
 *   queue_embeddings_failed: mixed
 * }
 */
function opsQueueStats(): array
{
    opsEndTenancy();

    $default = opsToken(config('queue.default', ''));
    $connections = config('queue.connections', []);
    $connectionConfig = is_array($connections) ? ($connections[$default] ?? null) : null;
    $driver = is_array($connectionConfig) ? opsToken($connectionConfig['driver'] ?? null) : 'unknown';

    $result = [
        'queue_connection' => $default,
        'queue_driver' => $driver,
        'queue_jobs_table' => 'missing',
        'queue_failed_table' => 'missing',
        'queue_embeddings_backlog' => 'unknown',
        'queue_embeddings_failed' => 'unknown',
    ];

    if (! is_array($connectionConfig) || $driver !== 'database') {
        return $result;
    }

    $queueConnectionName = $connectionConfig['connection'] ?? null;
    $jobsTable = is_string($connectionConfig['table'] ?? null) && $connectionConfig['table'] !== ''
        ? $connectionConfig['table']
        : 'jobs';
    $failedConfig = config('queue.failed', []);
    $failedTable = is_array($failedConfig) && is_string($failedConfig['table'] ?? null) && $failedConfig['table'] !== ''
        ? $failedConfig['table']
        : 'failed_jobs';
    $failedConnectionName = is_array($failedConfig) ? ($failedConfig['database'] ?? null) : null;

    try {
        $connectionName = is_string($queueConnectionName) && $queueConnectionName !== '' ? $queueConnectionName : null;
        $queueConnection = DB::connection($connectionName);

        if ($queueConnection->getSchemaBuilder()->hasTable($jobsTable)) {
            $result['queue_jobs_table'] = 'present';
            $result['queue_embeddings_backlog'] = (int) $queueConnection
                ->table($jobsTable)
                ->where('queue', EMBEDDINGS_QUEUE)
                ->count();
        }
    } catch (Throwable) {
        $result['queue_jobs_table'] = 'missing';
    }

    try {
        $connectionName = is_string($failedConnectionName) && $failedConnectionName !== ''
            ? $failedConnectionName
            : (is_string($queueConnectionName) && $queueConnectionName !== '' ? $queueConnectionName : null);
        $failedConnection = DB::connection($connectionName);

        if ($failedConnection->getSchemaBuilder()->hasTable($failedTable)) {
            $result['queue_failed_table'] = 'present';
            $result['queue_embeddings_failed'] = (int) $failedConnection
                ->table($failedTable)
                ->where('queue', EMBEDDINGS_QUEUE)
                ->count();
        }
    } catch (Throwable) {
        $result['queue_failed_table'] = 'missing';
    }

    return $result;
}

function opsOutputQueueStats(array $stats): void
{
    opsLine('queue_connection', $stats['queue_connection']);
    opsLine('queue_driver', $stats['queue_driver']);
    opsLine('queue_jobs_table', $stats['queue_jobs_table']);
    opsLine('queue_failed_table', $stats['queue_failed_table']);
    opsLine('queue_embeddings_backlog', $stats['queue_embeddings_backlog']);
    opsLine('queue_embeddings_failed', $stats['queue_embeddings_failed']);
}

/**
 * Must be called while tenancy is initialized for the target tenant.
 *
 * @return array{
 *   active_products: int,
 *   current_embeddings: int,
 *   missing_embeddings: int,
 *   stale_embeddings: int,
 *   embedding_rows: int
 * }
 */
function opsCoverageForCurrentTenant(ProductSearchDocumentBuilder $builder, string $model): array
{
    $active = 0;
    $current = 0;
    $missing = 0;
    $stale = 0;
    $rows = ProductEmbedding::query()->count();

    Product::query()
        ->where('is_active', true)
        ->with('category')
        ->chunkById(200, function ($products) use ($builder, $model, &$active, &$current, &$missing, &$stale): void {
            $ids = $products->pluck('id')->all();
            $existing = ProductEmbedding::query()
                ->whereIn('product_id', $ids)
                ->where('model_version', $model)
                ->get()
                ->keyBy('product_id');

            foreach ($products as $product) {
                $active++;
                $row = $existing->get($product->id);

                if ($row === null) {
                    $missing++;

                    continue;
                }

                try {
                    $hash = $builder->hash($product);
                } catch (Throwable) {
                    $stale++;

                    continue;
                }

                if (hash_equals((string) $row->content_hash, $hash)) {
                    $current++;
                } else {
                    $stale++;
                }
            }
        });

    return [
        'active_products' => $active,
        'current_embeddings' => $current,
        'missing_embeddings' => $missing,
        'stale_embeddings' => $stale,
        'embedding_rows' => $rows,
    ];
}

/**
 * @return array{
 *   tenants_assigned: int,
 *   tenants_missing_table: int,
 *   active_products: int,
 *   current_embeddings: int,
 *   missing_embeddings: int,
 *   stale_embeddings: int,
 *   embedding_rows: int,
 *   candidate_ids: array<int, string>
 * }
 */
function opsScanAssignedCoverage(
    ProductSearchDocumentBuilder $builder,
    string $model,
    ?string $excludeTenantId = null,
    ?int $candidateLimit = null,
): array {
    $result = [
        'tenants_assigned' => 0,
        'tenants_missing_table' => 0,
        'active_products' => 0,
        'current_embeddings' => 0,
        'missing_embeddings' => 0,
        'stale_embeddings' => 0,
        'embedding_rows' => 0,
        'candidate_ids' => [],
    ];

    foreach (Tenant::query()->assigned()->orderBy('id')->get()->all() as $tenant) {
        $tenantId = (string) $tenant->id;

        if ($excludeTenantId !== null && $tenantId === $excludeTenantId) {
            continue;
        }

        if ($candidateLimit !== null && count($result['candidate_ids']) >= $candidateLimit) {
            break;
        }

        $result['tenants_assigned']++;

        try {
            opsInitializeTenant($tenant);
            $table = opsCurrentTenantEmbeddingTable();

            if (! $table['exists'] || ! $table['vector_ok']) {
                $result['tenants_missing_table']++;

                continue;
            }

            $coverage = opsCoverageForCurrentTenant($builder, $model);
            $result['active_products'] += $coverage['active_products'];
            $result['current_embeddings'] += $coverage['current_embeddings'];
            $result['missing_embeddings'] += $coverage['missing_embeddings'];
            $result['stale_embeddings'] += $coverage['stale_embeddings'];
            $result['embedding_rows'] += $coverage['embedding_rows'];

            if ($candidateLimit !== null
                && ($coverage['missing_embeddings'] > 0 || $coverage['stale_embeddings'] > 0)) {
                $result['candidate_ids'][] = $tenantId;
            }
        } catch (Throwable) {
            $result['tenants_missing_table']++;
        } finally {
            opsEndTenancy();
        }
    }

    return $result;
}

function opsOutputCoverage(array $coverage): void
{
    opsLine('tenants_assigned', $coverage['tenants_assigned']);
    opsLine('tenants_missing_table', $coverage['tenants_missing_table']);
    opsLine('active_products', $coverage['active_products']);
    opsLine('current_embeddings', $coverage['current_embeddings']);
    opsLine('missing_embeddings', $coverage['missing_embeddings']);
    opsLine('stale_embeddings', $coverage['stale_embeddings']);
    opsLine('embedding_rows', $coverage['embedding_rows']);
}

function opsResolveQaTenant(): ?Tenant
{
    $identifier = QA_TENANT_IDENTIFIER;
    $tenant = Tenant::query()->find($identifier);

    if ($tenant !== null) {
        return $tenant;
    }

    $rootDomain = (string) config('tenancy.root_domain', 'localhost');
    $domains = array_values(array_unique([$identifier, $identifier.'.'.$rootDomain]));

    return Tenant::query()
        ->whereHas('domains', fn (EloquentBuilder $query) => $query->whereIn('domain', $domains))
        ->first();
}

function opsModelVersion(): string
{
    return trim((string) config('semantic-search.model', 'embeddinggemma-300m-q4'));
}

function opsStatus(): int
{
    opsEndTenancy();
    opsOutputFlags();

    $health = opsHealth();
    opsOutputHealth($health);

    $vector = opsVectorState();
    opsOutputVectorState($vector);

    $migrations = opsTenantMigrationReport();
    opsOutputTenantMigrations($migrations);

    $builder = app(ProductSearchDocumentBuilder::class);
    $coverage = opsScanAssignedCoverage($builder, opsModelVersion());
    opsOutputCoverage($coverage);

    $coverageComplete = $coverage['tenants_missing_table'] === 0
        && $coverage['missing_embeddings'] === 0
        && $coverage['stale_embeddings'] === 0
        && $coverage['active_products'] === $coverage['current_embeddings'];
    opsLine('coverage_complete', $coverageComplete);

    opsOutputQueueStats(opsQueueStats());
    opsLine('status_ok', 'yes');

    return 0;
}

function opsPreparePreflight(): int
{
    opsEndTenancy();
    $failures = [];

    $health = opsHealth();
    opsOutputHealth($health);

    if (! $health['available']) {
        $failures[] = 'embedding_health';
    }

    $vector = opsVectorState();
    opsOutputVectorState($vector);

    if ($vector['driver'] !== 'pgsql') {
        $failures[] = 'db_driver';
    }

    if (! $vector['extension']) {
        $failures[] = 'vector_extension';
    }

    if (! $vector['public_vector']) {
        $failures[] = 'public_vector_type';
    }

    $migrations = opsTenantMigrationReport();
    opsOutputTenantMigrations($migrations);

    if ($migrations['missing'] > 0) {
        $failures[] = 'tenant_embedding_table';
    }

    $queue = opsQueueStats();
    opsOutputQueueStats($queue);

    if ($queue['queue_driver'] !== 'database') {
        $failures[] = 'queue_driver';
    }

    if ($queue['queue_jobs_table'] !== 'present') {
        $failures[] = 'queue_jobs_table';
    }

    if ($queue['queue_failed_table'] !== 'present') {
        $failures[] = 'queue_failed_table';
    }

    if ($failures !== []) {
        opsLine('prepare_preflight', 'fail');
        opsLine('prepare_preflight_failed', implode(',', array_unique($failures)));

        return 1;
    }

    opsLine('prepare_preflight', 'ok');

    return 0;
}

function opsQaTenantId(): int
{
    opsEndTenancy();
    $flags = opsFlags();

    if (! $flags['indexing']) {
        opsFail('indexing_disabled');
    }

    $tenant = opsResolveQaTenant();

    if ($tenant === null) {
        opsFail('qa_tenant_missing');
    }

    $tenantId = (string) $tenant->id;

    if (preg_match('/^[A-Za-z0-9._-]{1,128}$/', $tenantId) !== 1) {
        opsFail('qa_tenant_id_invalid');
    }

    try {
        opsInitializeTenant($tenant);
        $table = opsCurrentTenantEmbeddingTable();

        if (! $table['exists'] || ! $table['vector_ok']) {
            opsFail('qa_embedding_table_missing');
        }
    } catch (Throwable) {
        opsFail('qa_tenant_preflight_failed');
    } finally {
        opsEndTenancy();
    }

    echo $tenantId."\n";

    return 0;
}

function opsVerifyPilot(): int
{
    opsEndTenancy();
    $failures = [];

    $health = opsHealth();
    opsOutputHealth($health);

    if (! $health['available']) {
        $failures[] = 'embedding_health';
    }

    $tenant = opsResolveQaTenant();

    if ($tenant === null) {
        opsLine('qa_tenant', 'missing');
        opsLine('verify_pilot', 'fail');

        return 1;
    }

    opsLine('qa_tenant', 'resolved');

    try {
        opsInitializeTenant($tenant);
        $table = opsCurrentTenantEmbeddingTable();

        if (! $table['exists'] || ! $table['vector_ok']) {
            opsLine('qa_embedding_table', 'missing');
            $failures[] = 'qa_embedding_table';
        } else {
            opsLine('qa_embedding_table', 'ok');
        }

        $builder = app(ProductSearchDocumentBuilder::class);
        $coverage = opsCoverageForCurrentTenant($builder, opsModelVersion());

        opsLine('qa_active_products', $coverage['active_products']);
        opsLine('qa_current_embeddings', $coverage['current_embeddings']);
        opsLine('qa_missing_embeddings', $coverage['missing_embeddings']);
        opsLine('qa_stale_embeddings', $coverage['stale_embeddings']);
        opsLine('qa_embedding_rows', $coverage['embedding_rows']);

        if ($coverage['active_products'] <= 0
            || $coverage['missing_embeddings'] !== 0
            || $coverage['stale_embeddings'] !== 0
            || $coverage['active_products'] !== $coverage['current_embeddings']) {
            $failures[] = 'qa_coverage';
        }

        $semanticUsed = false;
        $total = 0;

        if ($table['exists'] && $table['vector_ok'] && $coverage['current_embeddings'] > 0) {
            try {
                // Process-only overrides: never persist to .env, config cache, or application cache.
                config([
                    'cache.default' => 'array',
                    'semantic-search.enabled' => true,
                ]);

                $search = app(ProductSearchService::class);
                $result = $search->search('synthetic semantic retrieval readiness check', [], 'relevance', 1, 5);
                $semanticUsed = ($result['semantic_used'] ?? false) === true;
                $total = (int) ($result['total'] ?? 0);
            } catch (Throwable) {
                $semanticUsed = false;
                $total = 0;
            }
        }

        opsLine('synthetic_semantic_used', $semanticUsed);
        opsLine('synthetic_semantic_total', $total);

        if (! $semanticUsed) {
            $failures[] = 'synthetic_semantic_used';
        }

        if ($total <= 0) {
            $failures[] = 'synthetic_semantic_results';
        }
    } catch (Throwable) {
        $failures[] = 'verify_pilot_exception';
    } finally {
        opsEndTenancy();
    }

    if ($failures !== []) {
        opsLine('verify_pilot', 'fail');
        opsLine('verify_pilot_failed', implode(',', array_unique($failures)));

        return 1;
    }

    opsLine('verify_pilot', 'ok');

    return 0;
}

function opsBatchCandidates(int $limit): int
{
    opsEndTenancy();
    $limit = max(1, min(25, $limit));
    $flags = opsFlags();

    if (! $flags['indexing']) {
        opsFail('indexing_disabled');
    }

    $qaTenant = opsResolveQaTenant();

    if ($qaTenant === null) {
        opsFail('qa_tenant_missing');
    }

    $qaId = (string) $qaTenant->id;
    $builder = app(ProductSearchDocumentBuilder::class);
    $scan = opsScanAssignedCoverage($builder, opsModelVersion(), $qaId, $limit);

    if ($scan['tenants_missing_table'] > 0) {
        opsFail('tenant_embedding_table_missing');
    }

    opsLine('batch_limit', $limit);
    opsLine('batch_candidates', count($scan['candidate_ids']));

    foreach ($scan['candidate_ids'] as $tenantId) {
        opsLine('batch_tenant', $tenantId);
    }

    return 0;
}

function opsEnablePreflight(): int
{
    opsEndTenancy();
    $failures = [];

    opsOutputFlags();
    $flags = opsFlags();

    if (! $flags['indexing']) {
        $failures[] = 'indexing_disabled_prepare_required';
    }

    $health = opsHealth();
    opsOutputHealth($health);

    if (! $health['available']) {
        $failures[] = 'embedding_health';
    }

    $vector = opsVectorState();
    opsOutputVectorState($vector);

    if ($vector['driver'] !== 'pgsql' || ! $vector['extension'] || ! $vector['public_vector']) {
        $failures[] = 'vector_requirements';
    }

    $migrations = opsTenantMigrationReport();
    opsOutputTenantMigrations($migrations);

    if ($migrations['missing'] > 0) {
        $failures[] = 'tenant_embedding_table';
    }

    $builder = app(ProductSearchDocumentBuilder::class);
    $coverage = opsScanAssignedCoverage($builder, opsModelVersion());
    opsOutputCoverage($coverage);

    $coverageComplete = $coverage['tenants_missing_table'] === 0
        && $coverage['missing_embeddings'] === 0
        && $coverage['stale_embeddings'] === 0
        && $coverage['active_products'] > 0
        && $coverage['active_products'] === $coverage['current_embeddings'];
    opsLine('coverage_complete', $coverageComplete);

    if (! $coverageComplete) {
        $failures[] = 'coverage';
    }

    $queue = opsQueueStats();
    opsOutputQueueStats($queue);

    if ($queue['queue_driver'] !== 'database'
        || $queue['queue_jobs_table'] !== 'present'
        || $queue['queue_failed_table'] !== 'present'
        || $queue['queue_embeddings_backlog'] !== 0
        || $queue['queue_embeddings_failed'] !== 0) {
        $failures[] = 'queue';
    }

    if ($failures !== []) {
        opsLine('enable_preflight', 'fail');
        opsLine('enable_preflight_failed', implode(',', array_unique($failures)));

        return 1;
    }

    opsLine('enable_preflight', 'ok');

    return 0;
}

function opsFlagsOutput(): int
{
    opsOutputFlags();

    return 0;
}

$root = realpath(dirname(__DIR__, 2));

if ($root === false) {
    opsFail('app_root_invalid');
}

$autoload = $root.'/vendor/autoload.php';
$bootstrap = $root.'/bootstrap/app.php';
$artisan = $root.'/artisan';

if (! is_file($autoload) || ! is_file($bootstrap) || ! is_file($artisan)) {
    opsFail('app_root_incomplete');
}

require $autoload;
$app = require $bootstrap;
$app->make(Kernel::class)->bootstrap();

$command = (string) ($argv[1] ?? '');

switch ($command) {
    case 'status':
        exit(opsStatus());

    case 'flags':
        exit(opsFlagsOutput());

    case 'prepare-preflight':
        exit(opsPreparePreflight());

    case 'qa-tenant-id':
        exit(opsQaTenantId());

    case 'verify-pilot':
        exit(opsVerifyPilot());

    case 'batch-candidates':
        $limit = 5;

        foreach (array_slice($argv, 2) as $argument) {
            if (preg_match('/^--limit=([0-9]{1,2})$/', (string) $argument, $matches) === 1) {
                $limit = (int) $matches[1];
            } else {
                opsFail('unsupported_argument');
            }
        }

        exit(opsBatchCandidates($limit));

    case 'enable-preflight':
        exit(opsEnablePreflight());

    default:
        opsFail('unknown_command');
}
