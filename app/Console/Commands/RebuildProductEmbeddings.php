<?php

namespace App\Console\Commands;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Tenant;
use App\Services\Search\ProductSearchDocumentBuilder;
use Illuminate\Console\Command;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use Throwable;

class RebuildProductEmbeddings extends Command
{
    protected $signature = 'search:reindex
        {--tenant= : Tenant ID or slug to reindex}
        {--all : Reindex every assigned tenant}
        {--force : Queue embeddings even when content hash and model version are unchanged}
        {--dry-run : Report what would be queued without dispatching jobs}';

    protected $description = 'Queue product embedding generation for one tenant or every assigned tenant';

    private const CHUNK_SIZE = 200;

    public function handle(ProductSearchDocumentBuilder $documents): int
    {
        if (! GenerateProductEmbedding::indexingEnabled()) {
            $this->error('Semantic indexing is disabled (set SEMANTIC_INDEXING_ENABLED=true or SEMANTIC_SEARCH_ENABLED=true).');

            return self::FAILURE;
        }

        $tenantOption = $this->option('tenant');
        $all = (bool) $this->option('all');
        $hasTenant = is_string($tenantOption) && $tenantOption !== '';

        if ($hasTenant && $all) {
            $this->error('Use either --tenant or --all, not both.');

            return self::FAILURE;
        }

        if (! $hasTenant && ! $all) {
            $this->error('Specify --tenant=<id|slug> or --all.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && Queue::connection() instanceof SyncQueue) {
            $this->error('The queue connection is synchronous; refusing to run embedding inference inline. Configure an asynchronous queue connection or use --dry-run.');

            return self::FAILURE;
        }

        $tenants = $hasTenant
            ? [$this->resolveTenant($tenantOption)]
            : Tenant::query()->assigned()->orderBy('id')->get()->all();

        if ($hasTenant && $tenants[0] === null) {
            $this->error('Tenant ['.$tenantOption.'] was not found.');

            return self::FAILURE;
        }

        if ($tenants === []) {
            $this->info('No assigned tenants found.');

            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');
        $totalQueued = 0;
        $totalSkipped = 0;
        $totalFailed = 0;

        foreach ($tenants as $tenant) {
            $initializedHere = false;

            try {
                if (! tenancy()->initialized || (string) tenant('id') !== (string) $tenant->id) {
                    if (tenancy()->initialized) {
                        tenancy()->end();
                    }

                    tenancy()->initialize($tenant);
                    $initializedHere = true;
                }

                $stats = $this->reindexTenant($tenant, $documents, $force, $dryRun);
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Tenant ['.$tenant->id.'] failed: '.$exception->getMessage());
                $totalFailed++;

                continue;
            } finally {
                if ($initializedHere && tenancy()->initialized) {
                    tenancy()->end();
                }
            }

            $totalQueued += $stats['queued'];
            $totalSkipped += $stats['skipped'];
            $totalFailed += $stats['failed'];

            if ($dryRun) {
                $this->info(sprintf(
                    'Tenant [%s] dry-run: %d would queue, %d skipped, %d failed.',
                    $tenant->id,
                    $stats['queued'],
                    $stats['skipped'],
                    $stats['failed'],
                ));
            } else {
                $this->info(sprintf(
                    'Tenant [%s]: %d queued, %d skipped, %d failed.',
                    $tenant->id,
                    $stats['queued'],
                    $stats['skipped'],
                    $stats['failed'],
                ));
            }
        }

        $this->line(sprintf(
            'Total: %d %s, %d skipped, %d failed.',
            $totalQueued,
            $dryRun ? 'would queue' : 'queued',
            $totalSkipped,
            $totalFailed,
        ));

        return $totalFailed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveTenant(string $identifier): ?Tenant
    {
        $tenant = Tenant::query()->find($identifier);

        if ($tenant !== null) {
            return $tenant;
        }

        $tenant = Tenant::query()
            ->whereHas('domains', fn ($query) => $query->where('domain', $identifier))
            ->first();

        if ($tenant !== null) {
            return $tenant;
        }

        $rootDomain = (string) config('tenancy.root_domain', 'localhost');

        return Tenant::query()
            ->whereHas('domains', fn ($query) => $query->where('domain', $identifier.'.'.$rootDomain))
            ->first();
    }

    /**
     * @return array{queued: int, skipped: int, failed: int}
     */
    private function reindexTenant(Tenant $tenant, ProductSearchDocumentBuilder $documents, bool $force, bool $dryRun): array
    {
        $modelVersion = (string) config('semantic-search.model', 'embeddinggemma-300m-q4');
        $queued = 0;
        $skipped = 0;
        $failed = 0;

        Product::query()
            ->chunkById(self::CHUNK_SIZE, function ($products) use ($tenant, $documents, $force, $dryRun, $modelVersion, &$queued, &$skipped, &$failed): void {
                $existing = ProductEmbedding::query()
                    ->whereIn('product_id', $products->pluck('id')->all())
                    ->get()
                    ->keyBy('product_id');

                foreach ($products as $product) {
                    $row = $existing->get($product->id);
                    $needsEmbedding = $force;

                    if (! $needsEmbedding) {
                        if ($row === null || (string) $row->model_version !== $modelVersion) {
                            $needsEmbedding = true;
                        } else {
                            $currentHash = $documents->hash($product);
                            $needsEmbedding = ! hash_equals((string) $row->content_hash, $currentHash);
                        }
                    }

                    if (! $needsEmbedding) {
                        $skipped++;

                        continue;
                    }

                    if ($dryRun) {
                        $queued++;

                        continue;
                    }

                    try {
                        GenerateProductEmbedding::dispatch((string) $tenant->id, (int) $product->id, $force);
                        $queued++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }
            });

        return [
            'queued' => $queued,
            'skipped' => $skipped,
            'failed' => $failed,
        ];
    }
}
