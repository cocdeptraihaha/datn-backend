<?php

namespace App\Services\Search;

use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProductEmbeddingService
{
    public const STATUS_UPDATED = 'updated';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_STALE = 'stale';

    public const STATUS_MISSING = 'missing';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly EmbeddingService $embeddings,
        private readonly ProductSearchDocumentBuilder $documents,
    ) {}

    public function sync(int $productId, bool $force = false): string
    {
        $lock = Cache::lock($this->lockKey($productId), 30);

        if (! $lock->get()) {
            return self::STATUS_LOCKED;
        }

        try {
            $product = Product::query()->find($productId);

            if ($product === null) {
                return $this->deleteIfPresent($productId);
            }

            $modelVersion = $this->modelVersion();
            $document = $this->documents->build($product);
            $hash = $this->documents->hash($product);
            $existing = ProductEmbedding::query()->where('product_id', $productId)->first();

            if (! $force
                && $existing !== null
                && hash_equals((string) $existing->content_hash, $hash)
                && (string) $existing->model_version === $modelVersion) {
                return self::STATUS_SKIPPED;
            }

            $vector = $this->embeddings->embedProduct((string) $product->name, $document);

            if (! $this->isValidVector($vector)) {
                return self::STATUS_FAILED;
            }

            $current = Product::query()->find($productId);

            if ($current === null) {
                return $this->deleteIfPresent($productId);
            }

            if ($this->modelVersion() !== $modelVersion
                || ! hash_equals($this->documents->hash($current), $hash)) {
                return self::STATUS_STALE;
            }

            $this->storeEmbedding(
                $productId,
                $this->encodeVector($vector),
                $hash,
                $modelVersion,
            );

            StorefrontCache::invalidate();

            return self::STATUS_UPDATED;
        } finally {
            $lock->release();
        }
    }

    private function storeEmbedding(int $productId, string $embedding, string $hash, string $modelVersion): void
    {
        $now = now();

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Bind the vector through an explicit public.vector cast so the
            // PostgreSQL driver does not depend on search_path or text inference.
            DB::insert(
                'INSERT INTO product_embeddings (product_id, embedding, content_hash, model_version, embedded_at, created_at, updated_at)
                 VALUES (?, CAST(? AS public.vector), ?, ?, ?, ?, ?)
                 ON CONFLICT (product_id) DO UPDATE SET
                    embedding = EXCLUDED.embedding,
                    content_hash = EXCLUDED.content_hash,
                    model_version = EXCLUDED.model_version,
                    embedded_at = EXCLUDED.embedded_at,
                    updated_at = EXCLUDED.updated_at',
                [$productId, $embedding, $hash, $modelVersion, $now, $now, $now],
            );

            return;
        }

        ProductEmbedding::query()->updateOrCreate(
            ['product_id' => $productId],
            [
                'embedding' => $embedding,
                'content_hash' => $hash,
                'model_version' => $modelVersion,
                'embedded_at' => $now,
            ],
        );
    }

    private function deleteIfPresent(int $productId): string
    {
        $deleted = ProductEmbedding::query()->where('product_id', $productId)->delete();

        if ($deleted > 0) {
            StorefrontCache::invalidate();
        }

        return self::STATUS_MISSING;
    }

    /**
     * @param  array<int, mixed>|null  $vector
     */
    private function isValidVector(?array $vector): bool
    {
        $dimensions = (int) config('semantic-search.dimensions', 768);

        if ($vector === null || $dimensions <= 0 || count($vector) !== $dimensions || ! array_is_list($vector)) {
            return false;
        }

        foreach ($vector as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $vector
     */
    private function encodeVector(array $vector): string
    {
        return json_encode(array_map(static fn ($value): float => (float) $value, $vector), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private function modelVersion(): string
    {
        return (string) config('semantic-search.model', 'embeddinggemma-300m-q4');
    }

    private function lockKey(int $productId): string
    {
        $tenantId = tenant('id') ?? 'central';

        return 'semantic_search:embedding:'.$tenantId.':'.$productId;
    }
}
