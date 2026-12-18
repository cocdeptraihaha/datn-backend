<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Search\ProductEmbeddingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class GenerateProductEmbedding implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public string $tenantId,
        public int $productId,
        public bool $force = false,
    ) {
        $this->onQueue('embeddings');
        $this->afterCommit();
    }

    public static function indexingEnabled(): bool
    {
        $indexing = config('semantic-search.indexing_enabled');

        if ($indexing !== null) {
            return filter_var($indexing, FILTER_VALIDATE_BOOLEAN);
        }

        return filter_var(config('semantic-search.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function dispatchForTenant(?string $tenantId, int $productId, bool $force = false): bool
    {
        if (! self::indexingEnabled() || ! is_string($tenantId) || $tenantId === '') {
            return false;
        }

        self::dispatch($tenantId, $productId, $force);

        return true;
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->productId.($this->force ? ':force' : '');
    }

    public function uniqueFor(): int
    {
        return 300;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 120];
    }

    public function handle(ProductEmbeddingService $embeddings): void
    {
        if (! self::indexingEnabled() || $this->runningOnSyncConnection()) {
            return;
        }

        $initializedHere = false;

        try {
            $tenant = Tenant::query()->find($this->tenantId);

            if ($tenant === null) {
                return;
            }

            if (! tenancy()->initialized || (string) tenant('id') !== (string) $tenant->id) {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }

                tenancy()->initialize($tenant);
                $initializedHere = true;
            }

            $status = $embeddings->sync($this->productId, $this->force);
        } finally {
            // A queued job owns its tenant context: end it even when Stancl's
            // queue bootstrapper initialized the tenant from the payload, so a
            // failed/released attempt cannot leak tenancy to the central worker.
            if (tenancy()->initialized && ($initializedHere || $this->job !== null)) {
                tenancy()->end();
            }
        }

        if ($status === ProductEmbeddingService::STATUS_LOCKED) {
            if ($this->job !== null) {
                $this->release(10);
            }

            return;
        }

        if ($status === ProductEmbeddingService::STATUS_FAILED) {
            throw new RuntimeException(
                'Product embedding generation failed for product ['.$this->productId.'] in tenant ['.$this->tenantId.'].'
            );
        }
    }

    private function runningOnSyncConnection(): bool
    {
        if ($this->job === null) {
            return false;
        }

        $connection = $this->job->getConnectionName();

        if ($connection === 'sync') {
            return true;
        }

        return $connection !== null
            && config('queue.connections.'.$connection.'.driver') === 'sync';
    }
}
