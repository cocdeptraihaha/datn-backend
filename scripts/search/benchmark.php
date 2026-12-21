<?php

declare(strict_types=1);

/**
 * DATN hybrid-search quality benchmark (isolated SQLite :memory:).
 *
 * Offline:
 *   php scripts/search/benchmark.php --self-check
 *
 * Live sequential AI against an explicitly supplied loopback EmbeddingGemma HTTP API:
 *   php scripts/search/benchmark.php --embed-url=http://127.0.0.1:<loopback-port> --json-out=benchmark-result.json
 *
 * Safety:
 * - Forces APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:,
 *   CACHE_STORE=array, QUEUE_CONNECTION=sync before booting Laravel.
 * - Aborts before migrations if the resolved database is not sqlite :memory:.
 * - Never reads a real tenant, never calls a non-loopback embedding URL, and
 *   never fakes/simulates semantic scores. Without --embed-url semantic and
 *   hybrid results are explicitly unavailable; self-check is diagnostic only.
 */

require_once __DIR__.'/../../vendor/autoload.php';

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Services\Search\EmbeddingService;
use App\Services\Search\ProductEmbeddingService;
use App\Services\Search\ProductSearchService;
use App\Services\Search\SearchQueryNormalizer;
use App\Services\Search\SemanticProductSearch;
use Database\Factories\TenantFactory;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const BENCHMARK_MODEL = 'embeddinggemma-300m-q4';
const BENCHMARK_DIMENSIONS = 768;
const BENCHMARK_TOP_K = 50;

/**
 * @return array<string, mixed>
 */
function benchmark_semantic_config(string $model, string $url, bool $enabled): array
{
    return [
        'enabled' => $enabled,
        'url' => $url,
        'model' => $model,
        'dimensions' => BENCHMARK_DIMENSIONS,
        'connect_timeout' => 0.3,
        'query_timeout' => 1.0,
        'product_timeout' => 5.0,
        'query_cache_ttl' => 86400,
        'cache_ttl' => 300,
        'candidates' => 50,
        'min_length' => 3,
        'indexing_enabled' => $enabled,
    ];
}

/**
 * @param  array<int, string>  $argv
 * @return array<string, mixed>
 */
function benchmark_parse_args(array $argv): array
{
    $options = [
        'self-check' => false,
        'embed-url' => null,
        'model' => BENCHMARK_MODEL,
        'queries' => __DIR__.'/fixtures/queries.json',
        'products' => __DIR__.'/fixtures/products.json',
        'json-out' => null,
        'details' => false,
        'help' => false,
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = (string) $argv[$i];
        if ($arg === '--self-check') {
            $options['self-check'] = true;

            continue;
        }
        if ($arg === '--details') {
            $options['details'] = true;

            continue;
        }
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;

            continue;
        }
        if (! str_starts_with($arg, '--')) {
            throw new InvalidArgumentException("Unexpected argument: {$arg}");
        }
        $key = substr($arg, 2);
        $value = null;
        if (str_contains($key, '=')) {
            [$key, $value] = explode('=', $key, 2);
        } elseif ($i + 1 < $count) {
            $value = (string) $argv[++$i];
        }
        if (! array_key_exists($key, $options)) {
            throw new InvalidArgumentException("Unknown option: --{$key}");
        }
        if ($value === null) {
            throw new InvalidArgumentException("Option --{$key} requires a value");
        }
        $options[$key] = $value;
    }

    return $options;
}

function benchmark_is_loopback_host(string $host): bool
{
    $host = strtolower(trim($host, '[]'));
    if ($host === '' || $host === false) {
        return false;
    }
    if ($host === 'localhost' || $host === '127.0.0.1') {
        return true;
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return str_starts_with($host, '127.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $packed = @inet_pton($host);

        return $packed !== false && $packed === inet_pton('::1');
    }

    return false;
}

function benchmark_validate_embed_url(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    if (! is_array($parts)) {
        throw new InvalidArgumentException('embed URL is not parseable');
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (! in_array($scheme, ['http', 'https'], true)) {
        throw new InvalidArgumentException('embed URL must use http or https');
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('embed URL must not contain credentials');
    }
    if (isset($parts['query']) || isset($parts['fragment'])) {
        throw new InvalidArgumentException('embed URL must not contain a query or fragment');
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '' && rtrim($path, '/') !== '') {
        throw new InvalidArgumentException('embed URL path must be empty or /');
    }
    $host = (string) ($parts['host'] ?? '');
    if (! benchmark_is_loopback_host($host)) {
        throw new InvalidArgumentException('embed URL host must be loopback (localhost, 127.0.0.0/8, ::1)');
    }

    return rtrim($url, '/');
}

function benchmark_force_isolated_environment(): void
{
    $env = [
        'APP_ENV' => 'testing',
        'APP_MAINTENANCE_DRIVER' => 'file',
        'BCRYPT_ROUNDS' => '4',
        'BROADCAST_CONNECTION' => 'null',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_HOST' => '',
        'DB_PORT' => '',
        'DB_USERNAME' => '',
        'DB_PASSWORD' => '',
        'DB_URL' => '',
        'TENANCY_TEMPLATE_CONNECTION' => 'sqlite',
        'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array',
        'SESSION_DRIVER' => 'array',
        'PULSE_ENABLED' => 'false',
        'TELESCOPE_ENABLED' => 'false',
        'NIGHTWATCH_ENABLED' => 'false',
    ];
    foreach ($env as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}

function benchmark_assert_isolated_config(): void
{
    $connection = config('database.default');
    $database = config('database.connections.sqlite.database');
    $cache = config('cache.default');
    $queue = config('queue.default');

    if ($connection !== 'sqlite' || $database !== ':memory:') {
        throw new RuntimeException(
            'Refusing to continue: expected DB_CONNECTION=sqlite and DB_DATABASE=:memory:, got '
            .var_export($connection, true).' / '.var_export($database, true)
        );
    }
    if ($cache !== 'array' || $queue !== 'sync') {
        throw new RuntimeException(
            'Refusing to continue: expected CACHE_STORE=array and QUEUE_CONNECTION=sync, got '
            .var_export($cache, true).' / '.var_export($queue, true)
        );
    }
    if (app()->environment() !== 'testing') {
        throw new RuntimeException('Refusing to continue: APP_ENV must be testing');
    }
}

/**
 * @return array{products: array<int, array<string, mixed>>, queries: array<int, array<string, mixed>>, meta: array<string, mixed>}
 */
function benchmark_load_fixtures(string $queriesPath, string $productsPath): array
{
    if (! is_file($productsPath) || ! is_file($queriesPath)) {
        throw new RuntimeException('Fixture files not found');
    }
    $products = json_decode((string) file_get_contents($productsPath), true, 512, JSON_THROW_ON_ERROR);
    $queriesDoc = json_decode((string) file_get_contents($queriesPath), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($products) || ! array_is_list($products)) {
        throw new RuntimeException('products fixture must be a JSON array');
    }
    if (! is_array($queriesDoc) || ! is_array($queriesDoc['queries'] ?? null)) {
        throw new RuntimeException('queries fixture is malformed');
    }

    $expectedGroups = [
        'vi_diacritics',
        'vi_no_diacritics',
        'en',
        'vi_en_mix',
        'use_case',
        'exact_name',
        'sku',
        'irrelevant',
        'typo',
    ];
    if (($queriesDoc['groups'] ?? null) !== $expectedGroups) {
        throw new RuntimeException('queries fixture groups do not match the required 9 groups');
    }

    $queries = array_values($queriesDoc['queries']);
    if (count($queries) < 50) {
        throw new RuntimeException('queries fixture must contain at least 50 labeled queries');
    }

    $productIds = [];
    $activeIds = [];
    $inactiveIds = [];
    $skuById = [];
    $groupCounts = array_fill_keys($expectedGroups, 0);
    $semanticUses = 0;
    $rankGuards = 0;
    $seenQueryIds = [];
    $seenGroupQueries = [];
    $queryTexts = [];
    $exactSkuQueries = 0;

    foreach ($products as $product) {
        if (! is_array($product) || ! isset($product['id'])) {
            throw new RuntimeException('Malformed product fixture row');
        }
        $id = (int) $product['id'];
        if (isset($productIds[$id])) {
            throw new RuntimeException("Duplicate fixture product id {$id}");
        }
        $productIds[$id] = true;
        if (($product['is_active'] ?? true) === true) {
            $activeIds[$id] = true;
        } else {
            $inactiveIds[$id] = true;
        }
        $skuById[$id] = mb_strtolower(trim((string) ($product['sku'] ?? '')));
        if (trim((string) ($product['name'] ?? '')) === '' || trim((string) ($product['category']['slug'] ?? '')) === '') {
            throw new RuntimeException("Incomplete product fixture {$id}");
        }
    }
    if (count($activeIds) < 30) {
        throw new RuntimeException('fixtures must expose at least 30 active synthetic products');
    }
    if ($inactiveIds === []) {
        throw new RuntimeException('fixtures must include at least one inactive product guard');
    }

    foreach ($queries as $query) {
        $qid = (string) ($query['id'] ?? '');
        $group = (string) ($query['group'] ?? '');
        $text = trim((string) ($query['query'] ?? ''));
        if ($qid === '' || $text === '') {
            throw new RuntimeException('Query fixture row is missing id or query text');
        }
        if (isset($seenQueryIds[$qid])) {
            throw new RuntimeException("Duplicate query id {$qid}");
        }
        $seenQueryIds[$qid] = true;
        if (! isset($groupCounts[$group])) {
            throw new RuntimeException("Unknown query group {$group}");
        }
        $dupKey = $group."\0".$text;
        if (isset($seenGroupQueries[$dupKey])) {
            throw new RuntimeException("Duplicate query in group {$group}: {$text}");
        }
        $seenGroupQueries[$dupKey] = true;
        $queryTexts[$text] = true;
        $groupCounts[$group]++;
        $expectedIds = array_map('intval', (array) ($query['expected_ids'] ?? []));
        if ($group === 'irrelevant' && $expectedIds !== []) {
            throw new RuntimeException("Irrelevant query {$qid} must not expect products");
        }
        if ($group !== 'irrelevant' && $expectedIds === []) {
            throw new RuntimeException("Non-irrelevant query {$qid} must have expected products");
        }
        foreach ($expectedIds as $expectedId) {
            if (! isset($productIds[$expectedId])) {
                throw new RuntimeException("Query {$qid} expects unknown product {$expectedId}");
            }
            if (isset($inactiveIds[$expectedId])) {
                throw new RuntimeException("Query {$qid} expects inactive product {$expectedId}");
            }
        }
        if (($query['semantic_use'] ?? false) === true) {
            $semanticUses++;
        }
        if (isset($query['rank_guard'])) {
            $above = (int) ($query['rank_guard']['above_id'] ?? 0);
            $below = (int) ($query['rank_guard']['below_id'] ?? 0);
            if (! isset($activeIds[$above]) || ! isset($activeIds[$below]) || $above === $below) {
                throw new RuntimeException("Invalid rank_guard on {$qid}");
            }
            $rankGuards++;
        }
        if ($group === 'sku' && in_array(mb_strtolower($text), $skuById, true)) {
            $exactSkuQueries++;
        }
    }

    $requiredExamples = [
        'Dụng cụ rán trứng',
        'Đồ dùng mang nước đi học',
        'Tôi muốn uống sinh tố',
        'Quà tặng tân gia',
        'Đồ dùng nấu cơm',
        'chao chong dinh',
        'wireless headphones',
        'tai nghe wireless',
        'iphone 15',
    ];
    foreach ($requiredExamples as $example) {
        if (! isset($queryTexts[$example])) {
            throw new RuntimeException("Fixture missing plan example query: {$example}");
        }
    }
    if ($semanticUses === 0) {
        throw new RuntimeException('Fixtures must include semantic use-case queries');
    }

    return [
        'products' => $products,
        'queries' => $queries,
        'meta' => [
            'products_total' => count($products),
            'products_active' => count($activeIds),
            'products_inactive_guard' => count($inactiveIds),
            'queries_total' => count($queries),
            'group_counts' => $groupCounts,
            'semantic_use_queries' => $semanticUses,
            'rank_guard_queries' => $rankGuards,
            'exact_sku_queries' => $exactSkuQueries,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function benchmark_score_rankings(array $queries, array $rankings): array
{
    $relevant = [];
    $irrelevant = [];
    $groups = [];
    foreach ($queries as $query) {
        $group = (string) $query['group'];
        $groups[$group] = true;
        if (empty($query['expected_ids'])) {
            $irrelevant[] = $query;
        } else {
            $relevant[] = $query;
        }
    }
    $groups = array_keys($groups);
    sort($groups, SORT_STRING);

    $aggregate = static function (array $subset) use ($rankings): array {
        if ($subset === []) {
            return ['query_count' => 0, 'top1' => null, 'recall_at_5' => null, 'mrr' => null];
        }
        $top1Hits = 0;
        $recallSum = 0.0;
        $reciprocalSum = 0.0;
        foreach ($subset as $query) {
            $qid = (string) $query['id'];
            $expected = array_map('intval', (array) $query['expected_ids']);
            $returned = array_map('intval', (array) ($rankings[$qid] ?? []));
            if ($returned !== [] && in_array($returned[0], $expected, true)) {
                $top1Hits++;
            }
            $top = array_slice($returned, 0, 5);
            $hitsAt5 = 0;
            foreach ($expected as $pid) {
                if (in_array($pid, $top, true)) {
                    $hitsAt5++;
                }
            }
            $recallSum += $hitsAt5 / count($expected);
            $firstRank = null;
            foreach ($returned as $index => $pid) {
                if (in_array($pid, $expected, true)) {
                    $firstRank = $index + 1;
                    break;
                }
            }
            if ($firstRank !== null) {
                $reciprocalSum += 1.0 / $firstRank;
            }
        }
        $count = count($subset);

        return [
            'query_count' => $count,
            'top1' => round($top1Hits / $count, 4),
            'recall_at_5' => round($recallSum / $count, 4),
            'mrr' => round($reciprocalSum / $count, 4),
        ];
    };

    $perGroup = [];
    foreach ($groups as $group) {
        $groupRelevant = array_values(array_filter($relevant, static fn (array $q): bool => $q['group'] === $group));
        $groupIrrelevant = array_values(array_filter($irrelevant, static fn (array $q): bool => $q['group'] === $group));
        if ($groupRelevant !== []) {
            $perGroup[$group] = $aggregate($groupRelevant);
        } elseif ($groupIrrelevant !== []) {
            $falsePositives = 0;
            foreach ($groupIrrelevant as $query) {
                if (($rankings[(string) $query['id']] ?? []) !== []) {
                    $falsePositives++;
                }
            }
            $perGroup[$group] = [
                'query_count' => count($groupIrrelevant),
                'no_answer_false_positive_rate' => round($falsePositives / count($groupIrrelevant), 4),
            ];
        } else {
            $perGroup[$group] = ['query_count' => 0];
        }
    }

    $noAnswerFalsePositives = 0;
    foreach ($irrelevant as $query) {
        if (($rankings[(string) $query['id']] ?? []) !== []) {
            $noAnswerFalsePositives++;
        }
    }

    $guardChecked = 0;
    $guardPassed = 0;
    foreach ($queries as $query) {
        if (! isset($query['rank_guard'])) {
            continue;
        }
        $returned = array_map('intval', (array) ($rankings[(string) $query['id']] ?? []));
        $above = (int) $query['rank_guard']['above_id'];
        $below = (int) $query['rank_guard']['below_id'];
        if (! in_array($above, $returned, true) && ! in_array($below, $returned, true)) {
            continue;
        }
        $guardChecked++;
        $aboveIndex = array_search($above, $returned, true);
        $belowIndex = array_search($below, $returned, true);
        if ($aboveIndex !== false && ($belowIndex === false || $aboveIndex < $belowIndex)) {
            $guardPassed++;
        }
    }

    return [
        'overall' => $aggregate($relevant),
        'per_group' => $perGroup,
        'no_answer_queries' => count($irrelevant),
        'no_answer_false_positive_rate' => $irrelevant === []
            ? null
            : round($noAnswerFalsePositives / count($irrelevant), 4),
        'rank_guard_checked' => $guardChecked,
        'rank_guard_passed' => $guardPassed,
    ];
}

/**
 * @param  array<int, float>  $latencies
 * @return array<string, mixed>
 */
function benchmark_latency_summary(array $latencies): array
{
    if ($latencies === []) {
        return ['count' => 0, 'avg_ms' => null, 'p95_ms' => null, 'max_ms' => null];
    }
    sort($latencies, SORT_NUMERIC);
    $count = count($latencies);
    $p95Rank = (int) ceil(0.95 * $count);
    $p95Index = min($count - 1, max(0, $p95Rank - 1));

    return [
        'count' => $count,
        'avg_ms' => round(array_sum($latencies) / $count, 3),
        'p95_ms' => round($latencies[$p95Index], 3),
        'max_ms' => round($latencies[$count - 1], 3),
    ];
}

/**
 * @return array{app: Application, tenant: Tenant, domain: string, console: ConsoleKernel}
 */
function benchmark_bootstrap_isolated_laravel(): array
{
    benchmark_force_isolated_environment();
    $backendRoot = dirname(__DIR__, 2);
    $app = require $backendRoot.'/bootstrap/app.php';
    $console = $app->make(ConsoleKernel::class);
    $console->bootstrap();

    benchmark_assert_isolated_config();
    config(['tenancy.bootstrappers' => []]);
    config(['tenancy.database.central_connection' => 'sqlite']);
    config(['tenancy.database.template_tenant_connection' => null]);
    config(['semantic-search' => benchmark_semantic_config(BENCHMARK_MODEL, '', false)]);

    $exit = $console->call('migrate', ['--force' => true]);
    if ($exit !== 0) {
        throw new RuntimeException('Central migration failed: '.$console->output());
    }

    $exit = $console->call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--force' => true,
        '--realpath' => true,
    ]);
    if ($exit !== 0) {
        throw new RuntimeException('Tenant migration failed: '.$console->output());
    }

    /** @var Tenant $tenant */
    $tenant = Event::fakeFor(static fn () => TenantFactory::new()->create());
    $domain = 'benchmark-search.localhost';
    $tenant->domains()->create(['domain' => $domain]);
    tenancy()->initialize($tenant);

    return ['app' => $app, 'tenant' => $tenant, 'domain' => $domain, 'console' => $console];
}

/**
 * @param  array<int, array<string, mixed>>  $products
 */
function benchmark_seed_products(array $products): void
{
    config(['semantic-search' => benchmark_semantic_config(BENCHMARK_MODEL, '', false)]);
    $baseTime = now()->startOfMinute();

    foreach ($products as $fixture) {
        $fixtureId = (int) $fixture['id'];
        $categorySlug = (string) $fixture['category']['slug'];
        $category = Category::query()->firstOrCreate(
            ['slug' => $categorySlug],
            ['name' => (string) $fixture['category']['name']],
        );

        $product = new Product([
            'category_id' => $category->id,
            'name' => (string) $fixture['name'],
            'slug' => (string) $fixture['slug'],
            'description' => (string) ($fixture['description'] ?? ''),
            'brand' => (string) ($fixture['brand'] ?? ''),
            'base_price' => (float) ($fixture['price'] ?? 0),
            'specs' => $fixture['specs'] ?? [],
            'is_active' => (bool) ($fixture['is_active'] ?? true),
        ]);
        $timestamp = $baseTime->copy()->addSeconds($fixtureId);
        $product->created_at = $timestamp;
        $product->updated_at = $timestamp;

        if (! $product->saveQuietly() || (int) $product->id !== $fixtureId) {
            throw new RuntimeException(
                "Fixture product id mismatch: expected {$fixtureId}, got ".var_export($product->id, true)
            );
        }

        $variant = new ProductVariant([
            'product_id' => $product->id,
            'sku' => (string) $fixture['sku'],
            'price' => (float) ($fixture['price'] ?? 0),
            'stock_quantity' => 50,
            'options_summary' => $fixture['variant_options'] ?? [],
            'is_active' => true,
        ]);
        $variant->created_at = $timestamp;
        $variant->updated_at = $timestamp;
        $variant->saveQuietly();
    }
}

function benchmark_run_legacy_keyword_like(string $query): array
{
    $builder = Product::query()->where('is_active', true);
    $builder->where(static function ($inner) use ($query): void {
        $inner->whereLike('name', "%{$query}%")->orWhereLike('brand', "%{$query}%");
    });

    return array_map('intval', $builder->latest()->limit(BENCHMARK_TOP_K)->pluck('id')->all());
}

/**
 * @return array{ids: array<int, int>, failed: bool, semantic_used: ?bool}
 */
function benchmark_run_keyword_service(ProductSearchService $service, string $query): array
{
    $result = $service->search($query, [], 'relevance', 1, BENCHMARK_TOP_K, false);

    return [
        'ids' => array_map('intval', (array) $result['ids']),
        'failed' => false,
        'semantic_used' => null,
    ];
}

/**
 * @return array{ids: array<int, int>, failed: bool, semantic_used: ?bool}
 */
function benchmark_run_semantic_service(
    SearchQueryNormalizer $normalizer,
    EmbeddingService $embedding,
    SemanticProductSearch $semanticSearch,
    string $query,
): array {
    $normalized = $normalizer->normalize($query);
    if ($normalized['tokens'] === []) {
        return ['ids' => [], 'failed' => false, 'semantic_used' => false];
    }

    $vector = $embedding->embedQuery((string) $normalized['normalized']);
    if (! is_array($vector) || count($vector) !== BENCHMARK_DIMENSIONS) {
        return ['ids' => [], 'failed' => true, 'semantic_used' => false];
    }
    foreach ($vector as $value) {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            return ['ids' => [], 'failed' => true, 'semantic_used' => false];
        }
    }

    try {
        $rows = $semanticSearch->search($vector, [], (int) config('semantic-search.candidates', 50));
    } catch (Throwable) {
        return ['ids' => [], 'failed' => true, 'semantic_used' => false];
    }

    $ids = [];
    foreach ($rows as $row) {
        if (isset($row['product_id'])) {
            $ids[] = (int) $row['product_id'];
        }
    }

    return ['ids' => $ids, 'failed' => false, 'semantic_used' => true];
}

/**
 * @return array{ids: array<int, int>, failed: bool, semantic_used: ?bool}
 */
function benchmark_run_hybrid_service(ProductSearchService $service, string $query): array
{
    $result = $service->search($query, [], 'relevance', 1, BENCHMARK_TOP_K, true);

    return [
        'ids' => array_map('intval', (array) $result['ids']),
        'failed' => false,
        'semantic_used' => (bool) ($result['semantic_used'] ?? false),
    ];
}

/**
 * @param  callable(string): array{ids: array<int, int>, failed: bool, semantic_used: ?bool}  $runner
 * @param  array<int, array<string, mixed>>  $queries
 * @param  array<int, int>  $inactiveIds
 * @return array<string, mixed>
 */
function benchmark_run_method(callable $runner, array $queries, array $inactiveIds, bool $includeDetails): array
{
    $rankings = [];
    $latencies = [];
    $failedQueries = [];
    $semanticUsed = 0;
    $semanticExpected = 0;
    $semanticFlagSeen = false;

    Cache::flush();

    foreach ($queries as $query) {
        $qid = (string) $query['id'];
        $started = hrtime(true);
        try {
            $response = $runner((string) $query['query']);
        } catch (Throwable $exc) {
            $response = ['ids' => [], 'failed' => true, 'semantic_used' => null];
            $failedQueries[$qid] = $exc->getMessage();
        }
        $latencies[] = (hrtime(true) - $started) / 1_000_000;
        $ids = array_map('intval', (array) ($response['ids'] ?? []));
        $rankings[$qid] = $ids;
        if (($response['failed'] ?? false) === true && ! isset($failedQueries[$qid])) {
            $failedQueries[$qid] = 'inference_failed';
        }
        $semanticFlag = $response['semantic_used'] ?? null;
        if ($semanticFlag !== null) {
            $semanticFlagSeen = true;
            if (($query['expected_ids'] ?? []) !== [] && ($query['group'] ?? '') !== 'sku') {
                $semanticExpected++;
            }
            if ($semanticFlag === true) {
                $semanticUsed++;
            }
        }
    }

    $inactiveLeaks = [];
    foreach ($rankings as $qid => $ids) {
        $leaked = array_values(array_intersect($ids, $inactiveIds));
        if ($leaked !== []) {
            $inactiveLeaks[$qid] = $leaked;
        }
    }

    $result = [
        'metrics' => benchmark_score_rankings($queries, $rankings),
        'latency_ms' => benchmark_latency_summary($latencies),
        'query_count' => count($queries),
        'failed_queries' => count($failedQueries),
        'inactive_leaks' => count($inactiveLeaks),
        'inactive_leak_details' => $inactiveLeaks,
    ];
    if ($semanticFlagSeen) {
        $result['semantic_used_queries'] = $semanticUsed;
        $result['semantic_expected_queries'] = $semanticExpected;
    }

    if ($includeDetails) {
        $result['details'] = [
            'rankings' => $rankings,
            'failed' => $failedQueries,
        ];
    }

    return $result;
}

/**
 * @param  array<int, array<string, mixed>>  $products
 * @return array<string, mixed>
 */
function benchmark_validate_embeddings(int $expectedCount, string $model): array
{
    $rows = ProductEmbedding::query()->orderBy('product_id')->get();
    if ($rows->count() !== $expectedCount) {
        throw new RuntimeException(
            "Expected {$expectedCount} product embeddings, found {$rows->count()}"
        );
    }

    $validated = 0;
    foreach ($rows as $row) {
        $vector = json_decode((string) $row->embedding, true);
        if (! is_array($vector) || ! array_is_list($vector) || count($vector) !== BENCHMARK_DIMENSIONS) {
            throw new RuntimeException("Product {$row->product_id} embedding is not a ".BENCHMARK_DIMENSIONS.'-dimension vector');
        }
        foreach ($vector as $value) {
            if (! is_int($value) && ! is_float($value)) {
                throw new RuntimeException("Product {$row->product_id} embedding has non-numeric component");
            }
            if (! is_finite((float) $value)) {
                throw new RuntimeException("Product {$row->product_id} embedding has non-finite component");
            }
        }
        if ((string) $row->model_version !== $model) {
            throw new RuntimeException("Product {$row->product_id} model version mismatch");
        }
        if (strlen((string) $row->content_hash) !== 64) {
            throw new RuntimeException("Product {$row->product_id} content hash is not sha256");
        }
        $validated++;
    }

    return ['rows' => $rows->count(), 'vectors_validated' => $validated, 'dimensions' => BENCHMARK_DIMENSIONS];
}

function benchmark_self_check_scoring(): void
{
    $syntheticQueries = [
        ['id' => 'S1', 'group' => 'exact', 'expected_ids' => [1]],
        ['id' => 'S2', 'group' => 'exact', 'expected_ids' => [2, 3]],
        ['id' => 'S3', 'group' => 'irrelevant', 'expected_ids' => []],
        ['id' => 'S4', 'group' => 'guard', 'expected_ids' => [4], 'rank_guard' => ['above_id' => 4, 'below_id' => 5]],
    ];
    $syntheticRankings = [
        'S1' => [1, 9],
        'S2' => [7, 2],
        'S3' => [8],
        'S4' => [5, 4],
    ];
    $scored = benchmark_score_rankings($syntheticQueries, $syntheticRankings);
    if ($scored['overall']['top1'] !== 0.3333
        || $scored['overall']['recall_at_5'] !== 0.8333
        || $scored['overall']['mrr'] !== 0.6667
        || $scored['no_answer_false_positive_rate'] !== 1.0
        || $scored['rank_guard_checked'] !== 1
        || $scored['rank_guard_passed'] !== 0) {
        throw new RuntimeException('Scoring self-check failed: '.json_encode($scored));
    }
}

function benchmark_self_check_live_wiring(): array
{
    $model = BENCHMARK_MODEL;
    $fakeUrl = 'http://127.0.0.1:18080';
    config(['semantic-search' => benchmark_semantic_config($model, $fakeUrl, true)]);
    config(['semantic-search.indexing_enabled' => false]);
    Cache::flush();

    $vector = array_fill(0, BENCHMARK_DIMENSIONS, 0.0);
    $vector[0] = 1.0;
    Http::preventStrayRequests();
    Http::fake([
        $fakeUrl.'/health' => Http::response([
            'status' => 'ok',
            'model' => $model,
            'dimensions' => BENCHMARK_DIMENSIONS,
        ]),
        $fakeUrl.'/embed/product' => Http::response([
            'embedding' => $vector,
            'dimensions' => BENCHMARK_DIMENSIONS,
            'model' => $model,
        ]),
        $fakeUrl.'/embed/query' => Http::response([
            'embedding' => $vector,
            'dimensions' => BENCHMARK_DIMENSIONS,
            'model' => $model,
        ]),
    ]);

    $embedding = app()->make(EmbeddingService::class);
    $health = $embedding->health();
    if (($health['available'] ?? false) !== true || (int) ($health['dimensions'] ?? 0) !== BENCHMARK_DIMENSIONS) {
        throw new RuntimeException('Live wiring health check failed: '.json_encode($health, JSON_UNESCAPED_UNICODE));
    }

    $indexer = app()->make(ProductEmbeddingService::class);
    $productIds = Product::query()->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    foreach ($productIds as $productId) {
        $status = $indexer->sync($productId, true);
        if ($status !== ProductEmbeddingService::STATUS_UPDATED) {
            throw new RuntimeException("Live wiring sync failed for product {$productId}: status={$status}");
        }
    }
    $validation = benchmark_validate_embeddings(count($productIds), $model);

    $productCalls = Http::recorded(
        static fn ($request): bool => str_ends_with($request->url(), '/embed/product')
    )->count();
    if ($productCalls !== count($productIds)) {
        throw new RuntimeException(
            'Live wiring expected '.count($productIds)." product calls, recorded {$productCalls}"
        );
    }

    $queryVector = $embedding->embedQuery('chảo chống dính');
    if (! is_array($queryVector) || count($queryVector) !== BENCHMARK_DIMENSIONS) {
        throw new RuntimeException('Live wiring query vector validation failed');
    }

    $search = app()->make(ProductSearchService::class);
    $result = $search->search('chảo chống dính', [], 'relevance', 1, 50, true);
    if (($result['semantic_used'] ?? false) !== true || empty($result['ids'])) {
        throw new RuntimeException('Live wiring hybrid/semantic path did not use semantic results');
    }

    config(['semantic-search' => benchmark_semantic_config($model, '', false)]);
    Cache::flush();

    return [
        'wiring_check_only_not_quality_scores' => true,
        'health_available' => true,
        'product_embedding_rows' => $validation['rows'],
        'vectors_validated' => $validation['vectors_validated'],
        'dimensions' => $validation['dimensions'],
        'embed_product_http_calls_recorded' => $productCalls,
        'query_vector_length' => count($queryVector),
        'hybrid_semantic_path_used' => true,
        'hybrid_result_count' => count((array) $result['ids']),
        'http_transport' => 'Http::fake loopback-patterned wiring only; no real AI or model quality scores',
    ];
}

function benchmark_self_check_guards(): void
{
    foreach (['http://10.0.0.1:8100', 'http://example.com', 'http://user:pass@127.0.0.1:8100', 'http://127.0.0.1:8100/path'] as $bad) {
        $rejected = false;
        try {
            benchmark_validate_embed_url($bad);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        if (! $rejected) {
            throw new RuntimeException("Unsafe embed URL was not rejected: {$bad}");
        }
    }
    foreach (['http://127.0.0.1:8100', 'http://localhost:8100', 'http://[::1]:8100'] as $good) {
        benchmark_validate_embed_url($good);
    }
}

/**
 * @return array<string, mixed>
 */
function benchmark_self_check(string $queriesPath, string $productsPath): array
{
    $fixtures = benchmark_load_fixtures($queriesPath, $productsPath);
    benchmark_self_check_scoring();
    benchmark_self_check_guards();

    $boot = benchmark_bootstrap_isolated_laravel();
    try {
        benchmark_seed_products($fixtures['products']);
        $inactiveIds = [];
        foreach ($fixtures['products'] as $product) {
            if (($product['is_active'] ?? true) !== true) {
                $inactiveIds[] = (int) $product['id'];
            }
        }

        /** @var ProductSearchService $search */
        $search = $boot['app']->make(ProductSearchService::class);
        $legacy = benchmark_run_method(
            static fn (string $query): array => [
                'ids' => benchmark_run_legacy_keyword_like($query),
                'failed' => false,
                'semantic_used' => null,
            ],
            $fixtures['queries'],
            $inactiveIds,
            false,
        );
        $keyword = benchmark_run_method(
            static fn (string $query): array => benchmark_run_keyword_service($search, $query),
            $fixtures['queries'],
            $inactiveIds,
            false,
        );

        if ($legacy['inactive_leaks'] !== 0 || $keyword['inactive_leaks'] !== 0) {
            throw new RuntimeException('Inactive product leaked into keyword self-check');
        }

        $wiring = benchmark_self_check_live_wiring();

        return [
            'benchmark' => 'datn-search-quality-benchmark',
            'mode' => 'self_check_offline',
            'fixtures' => $fixtures['meta'],
            'isolation' => [
                'app_env' => app()->environment(),
                'db_connection' => config('database.default'),
                'db_database' => config('database.connections.sqlite.database'),
                'cache_store' => config('cache.default'),
                'queue_connection' => config('queue.default'),
                'tenant_id' => tenant('id'),
            ],
            'checks' => [
                'fixtures' => 'passed',
                'scoring_math' => 'passed',
                'safety_guards' => 'passed',
                'isolated_sqlite_services' => 'passed',
                'inactive_filter' => 'passed',
                'live_wiring_http_fake' => 'passed',
            ],
            'keyword_self_check_diagnostics' => [
                'legacy_keyword_like' => $legacy,
                'keyword_flag_off_service' => $keyword,
            ],
            'wiring_self_check' => $wiring,
            'semantic_hybrid' => [
                'available' => false,
                'reason' => 'self-check never calls AI; live sequential AI requires --embed-url loopback',
            ],
            'note' => 'Offline self-check diagnostics only; no semantic/hybrid model quality scores were produced or simulated.',
        ];
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    }
}

/**
 * @return array<string, mixed>
 */
function benchmark_run_live(string $embedUrl, string $model, string $queriesPath, string $productsPath, bool $includeDetails): array
{
    $embedUrl = benchmark_validate_embed_url($embedUrl);
    $fixtures = benchmark_load_fixtures($queriesPath, $productsPath);
    $boot = benchmark_bootstrap_isolated_laravel();

    try {
        $semanticConfig = benchmark_semantic_config($model, $embedUrl, true);
        config(['semantic-search' => $semanticConfig]);
        Cache::flush();

        /** @var EmbeddingService $embedding */
        $embedding = $boot['app']->make(EmbeddingService::class);
        $health = $embedding->health();
        if (($health['available'] ?? false) !== true) {
            throw new RuntimeException(
                'Embedding service health check failed: '.json_encode($health, JSON_UNESCAPED_UNICODE)
            );
        }
        if (($health['model'] ?? null) !== $model || (int) ($health['dimensions'] ?? 0) !== BENCHMARK_DIMENSIONS) {
            throw new RuntimeException(
                'Embedding service model/dimensions mismatch: '.json_encode($health, JSON_UNESCAPED_UNICODE)
            );
        }

        benchmark_seed_products($fixtures['products']);
        config(['semantic-search' => $semanticConfig]);
        Cache::flush();

        /** @var ProductEmbeddingService $indexer */
        $indexer = $boot['app']->make(ProductEmbeddingService::class);
        $productLatencies = [];
        foreach ($fixtures['products'] as $fixture) {
            $productId = (int) $fixture['id'];
            $started = hrtime(true);
            $status = $indexer->sync($productId, true);
            $productLatencies[] = (hrtime(true) - $started) / 1_000_000;
            if ($status !== ProductEmbeddingService::STATUS_UPDATED) {
                throw new RuntimeException(
                    "Product embedding sync failed for fixture product {$productId}: status={$status}"
                );
            }
        }
        $embeddingValidation = benchmark_validate_embeddings(count($fixtures['products']), $model);

        $inactiveIds = [];
        foreach ($fixtures['products'] as $product) {
            if (($product['is_active'] ?? true) !== true) {
                $inactiveIds[] = (int) $product['id'];
            }
        }

        /** @var ProductSearchService $search */
        $search = $boot['app']->make(ProductSearchService::class);
        /** @var SearchQueryNormalizer $normalizer */
        $normalizer = $boot['app']->make(SearchQueryNormalizer::class);
        /** @var SemanticProductSearch $semanticSearch */
        $semanticSearch = $boot['app']->make(SemanticProductSearch::class);

        $legacy = benchmark_run_method(
            static fn (string $query): array => [
                'ids' => benchmark_run_legacy_keyword_like($query),
                'failed' => false,
                'semantic_used' => null,
            ],
            $fixtures['queries'],
            $inactiveIds,
            $includeDetails,
        );
        $legacy['description'] = 'Benchmark-side reproduction of pre-integration TenantProductController LIKE name/brand baseline (newest first).';

        $keyword = benchmark_run_method(
            static fn (string $query): array => benchmark_run_keyword_service($search, $query),
            $fixtures['queries'],
            $inactiveIds,
            $includeDetails,
        );
        $keyword['description'] = 'Actual ProductSearchService keyword path with semantic disabled (useSemantic=false).';

        $semantic = benchmark_run_method(
            static fn (string $query): array => benchmark_run_semantic_service($normalizer, $embedding, $semanticSearch, $query),
            $fixtures['queries'],
            $inactiveIds,
            $includeDetails,
        );
        $semantic['description'] = 'Actual SearchQueryNormalizer + EmbeddingService.embedQuery + SemanticProductSearch.search (no keyword fusion).';

        $hybrid = benchmark_run_method(
            static fn (string $query): array => benchmark_run_hybrid_service($search, $query),
            $fixtures['queries'],
            $inactiveIds,
            $includeDetails,
        );
        $hybrid['description'] = 'Actual ProductSearchService.search(..., useSemantic=true) with KeywordProductSearch + SemanticProductSearch + HybridRankingService.';

        return [
            'benchmark' => 'datn-search-quality-benchmark',
            'mode' => 'live_sequential_ai',
            'fixtures' => $fixtures['meta'],
            'isolation' => [
                'app_env' => app()->environment(),
                'db_connection' => config('database.default'),
                'db_database' => config('database.connections.sqlite.database'),
                'cache_store' => config('cache.default'),
                'queue_connection' => config('queue.default'),
                'tenant_id' => tenant('id'),
            ],
            'embedding' => [
                'url' => $embedUrl,
                'model' => $model,
                'dimensions' => BENCHMARK_DIMENSIONS,
                'health' => $health,
                'product_inference_calls' => count($fixtures['products']),
                'product_sync_latency_ms' => benchmark_latency_summary($productLatencies),
                'embeddings' => $embeddingValidation,
                'sequence' => 'one inference at a time: products indexed sequentially, then semantic and hybrid queries sequentially',
            ],
            'methods' => [
                'legacy_keyword_like' => $legacy,
                'keyword_flag_off' => $keyword,
                'semantic' => $semantic,
                'hybrid' => $hybrid,
            ],
            'latency_note' => 'Query cache is flushed before each method so semantic and hybrid each measure sequential live query embedding; product API/HTTP/cart load limits belong to load_harness.py.',
            'limits' => [
                'Synthetic fixture catalog only (36 active + 1 inactive guard products); not live tenant data.',
                'No filtering/sort benchmark in this script; API contract tests and load harness cover endpoint behavior.',
                'Semantic and hybrid quality depend on the real EmbeddingGemma service supplied through loopback --embed-url; no model scores are simulated.',
                'If a live query embedding fails, that query is counted in failed_queries and its ranking is empty; metrics are not hidden.',
                'Latency is measured in-process around the actual service call on an isolated SQLite :memory: database.',
            ],
        ];
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    }
}

function benchmark_help(): string
{
    return implode(PHP_EOL, [
        'DATN hybrid-search quality benchmark (isolated SQLite :memory:)',
        '',
        'Commands:',
        '  php scripts/search/benchmark.php --self-check',
        '  php scripts/search/benchmark.php --embed-url=http://127.0.0.1:<port> --json-out=benchmark-result.json',
        '  php scripts/search/benchmark.php --embed-url=http://127.0.0.1:<port> --details',
        '',
        'Options:',
        '  --self-check          Offline fixture/scoring/guard/isolated-keyword diagnostics; never calls AI',
        '  --embed-url=URL       Explicit loopback EmbeddingGemma HTTP API base URL (required for live AI)',
        '  --model=NAME          Expected embedding model (default embeddinggemma-300m-q4)',
        '  --queries=PATH        Labeled query fixture JSON (default fixtures/queries.json)',
        '  --products=PATH       Synthetic product fixture JSON (default fixtures/products.json)',
        '  --details             Include per-query rankings/failures in output',
        '  --json-out=PATH       Write JSON report to a file',
    ]);
}

function benchmark_main(array $argv): int
{
    try {
        $options = benchmark_parse_args($argv);
        if ($options['help']) {
            fwrite(STDOUT, benchmark_help().PHP_EOL);

            return 0;
        }

        if ($options['self-check']) {
            $report = benchmark_self_check((string) $options['queries'], (string) $options['products']);
        } else {
            if (! $options['embed-url']) {
                throw new InvalidArgumentException(
                    'Live mode requires --embed-url=http://127.0.0.1:<port> (or use --self-check for offline diagnostics)'
                );
            }
            $report = benchmark_run_live(
                (string) $options['embed-url'],
                (string) $options['model'],
                (string) $options['queries'],
                (string) $options['products'],
                (bool) $options['details'],
            );
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($options['json-out']) {
            file_put_contents((string) $options['json-out'], $json.PHP_EOL);
        }
        fwrite(STDOUT, $json.PHP_EOL);

        return 0;
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Benchmark failed: '.$exception->getMessage().PHP_EOL);

        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(benchmark_main($_SERVER['argv'] ?? []));
}
