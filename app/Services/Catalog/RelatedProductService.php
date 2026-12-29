<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Services\Search\ProductPriceFilter;
use App\Services\Search\SemanticProductSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RelatedProductService
{
    public const DEFAULT_LIMIT = 8;

    public const MAX_LIMIT = 24;

    public function __construct(
        private readonly SemanticProductSearch $semanticSearch,
        private readonly StorefrontProductPresenter $presenter,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function related(Product $source, int $limit = self::DEFAULT_LIMIT, array $filters = []): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $selected = [];
        $seen = [(int) $source->id => true];

        if ((bool) config('semantic-search.enabled', false)) {
            $vector = $this->sourceEmbedding($source);

            if ($vector !== null) {
                $rows = $this->semanticSearch->search($vector, $filters, $limit + 1);

                foreach ($rows as $row) {
                    $id = (int) ($row['product_id'] ?? 0);

                    if ($id <= 0 || isset($seen[$id])) {
                        continue;
                    }

                    $seen[$id] = true;
                    $selected[] = $id;

                    if (count($selected) >= $limit) {
                        break;
                    }
                }
            }
        }

        $categoryId = $source->category_id !== null ? (int) $source->category_id : null;

        if ($categoryId !== null && count($selected) < $limit) {
            $sameCategory = $this->latestActiveIds($limit - count($selected), $seen, $categoryId, $filters);

            foreach ($sameCategory as $id) {
                $seen[$id] = true;
                $selected[] = $id;
            }
        }

        if (count($selected) < $limit) {
            $latest = $this->latestActiveIds($limit - count($selected), $seen, filters: $filters);

            foreach ($latest as $id) {
                $seen[$id] = true;
                $selected[] = $id;
            }
        }

        if ($selected === []) {
            return [];
        }

        $builder = Product::query()
            ->where('is_active', true)
            ->whereIn('id', $selected);
        $this->applyFilters($builder, $filters);

        $products = $builder->with($this->presenter->relations())
            ->get()
            ->keyBy('id');

        $ordered = [];

        foreach ($selected as $id) {
            $product = $products->get($id);

            if ($product instanceof Product) {
                $ordered[] = $product;
            }
        }

        return $this->presenter->normalizeMany($ordered);
    }

    /**
     * @return array<int, mixed>|null
     */
    private function sourceEmbedding(Product $source): ?array
    {
        $raw = DB::table('product_embeddings')
            ->where('product_id', $source->id)
            ->where('model_version', (string) config('semantic-search.model', 'embeddinggemma-300m-q4'))
            ->value('embedding');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<int, bool>  $seen
     * @return array<int, int>
     */
    private function latestActiveIds(int $limit, array $seen, ?int $categoryId = null, array $filters = []): array
    {
        if ($limit <= 0) {
            return [];
        }

        $query = Product::query()
            ->where('is_active', true)
            ->whereNotIn('id', array_keys($seen));

        if ($categoryId !== null) {
            $query->where('category_id', $categoryId);
        }

        $this->applyFilters($query, $filters);

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /** @param Builder<Product> $query */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['category_id'])) {
            $roots = (array) $filters['category_id'];
            $query->whereRaw(CategoryHierarchy::productPredicate(rootCount: count($roots)), $roots);
        }
        $price = ProductPriceFilter::qualified($filters);
        if ($price['clauses'] !== []) {
            // These are the fixed, bound predicates shared with retrieval.
            $query->whereRaw(str_replace('p.', 'products.', implode(' AND ', $price['clauses'])), $price['bindings']);
        }
    }
}
