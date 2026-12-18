<?php

namespace App\Services\Search;

use App\Models\Category;

class ProductSearchService
{
    public const MAX_PER_PAGE = 100;

    public const MAX_PAGE = 1000000;

    private const ALLOWED_SORTS = ['relevance', 'price_asc', 'price_desc', 'latest'];

    public function __construct(
        private readonly SearchQueryNormalizer $normalizer,
        private readonly KeywordProductSearch $keywordSearch,
        private readonly SemanticProductSearch $semanticSearch,
        private readonly HybridRankingService $ranking,
        private readonly EmbeddingService $embedding,
    ) {}

    public function search(
        string $query,
        array $filters = [],
        string $sort = 'relevance',
        int $page = 1,
        int $perPage = 12,
        ?bool $useSemantic = null,
    ): array {
        $ranked = $this->rank($query, $filters, $sort, $useSemantic);

        $orderedIds = $ranked['ids'];
        $total = count($orderedIds);
        $perPage = $perPage > 0 ? min($perPage, self::MAX_PER_PAGE) : 12;
        $page = min(max(1, $page), self::MAX_PAGE);
        $lastPage = $total === 0 ? 1 : (int) ceil($total / $perPage);
        $pageIds = $page > $lastPage || $total === 0
            ? []
            : array_slice($orderedIds, ($page - 1) * $perPage, $perPage);

        return [
            'ids' => $pageIds,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
            'cacheable' => $ranked['cacheable'],
            'semantic_used' => $ranked['semantic_used'],
            'exact_sku' => $ranked['exact_sku'],
            'sort' => $ranked['sort'],
        ];
    }

    public function rank(
        string $query,
        array $filters = [],
        string $sort = 'relevance',
        ?bool $useSemantic = null,
    ): array {
        $normalized = $this->normalizer->normalize($query);
        $sort = $this->normalizeSort($sort);

        if ($normalized['tokens'] === []) {
            return [
                'ids' => [],
                'cacheable' => true,
                'semantic_used' => false,
                'exact_sku' => false,
                'sort' => $sort,
            ];
        }

        $filters = $this->normalizeFilters($filters);

        $keyword = $this->keywordSearch->search($normalized, $filters);
        $keywordIds = $keyword['ids'];
        $exactSkuIds = $keyword['exact_sku_ids'];
        $exactNameIds = $keyword['exact_name_ids'];

        $semantic = $this->retrieveSemantic($normalized, $filters, $useSemantic, $exactSkuIds !== []);

        $hybridIds = $this->ranking->combine(
            $keywordIds,
            $semantic['ids'],
            $exactSkuIds,
            $exactNameIds,
        );

        $orderedIds = $this->applySort($hybridIds, $sort, $keyword['items'], $semantic['rows']);

        return [
            'ids' => $orderedIds,
            'cacheable' => $semantic['cacheable'],
            'semantic_used' => $semantic['used'],
            'exact_sku' => $exactSkuIds !== [],
            'sort' => $sort,
        ];
    }

    private function retrieveSemantic(
        array $normalized,
        array $filters,
        ?bool $useSemantic,
        bool $exactSkuMatched,
    ): array {
        $enabled = $useSemantic ?? (bool) config('semantic-search.enabled', false);
        $minLength = (int) config('semantic-search.min_length', 3);
        $queryLength = mb_strlen($normalized['normalized']);

        if (! $enabled || $exactSkuMatched || $queryLength <= 0 || $queryLength < $minLength) {
            return ['ids' => [], 'rows' => [], 'used' => false, 'cacheable' => true];
        }

        try {
            $vector = $this->embedding->embedQuery($normalized['normalized']);
        } catch (\Throwable) {
            $vector = null;
        }

        if (! is_array($vector) || ! $this->isValidVector($vector)) {
            return ['ids' => [], 'rows' => [], 'used' => false, 'cacheable' => false];
        }

        try {
            $rows = $this->semanticSearch->search($vector, $filters);
        } catch (\Throwable) {
            return ['ids' => [], 'rows' => [], 'used' => false, 'cacheable' => false];
        }

        $ids = [];

        foreach ($rows as $row) {
            if (isset($row['product_id'])) {
                $ids[] = (int) $row['product_id'];
            }
        }

        return [
            'ids' => $ids,
            'rows' => $rows,
            'used' => true,
            'cacheable' => true,
        ];
    }

    private function applySort(array $hybridIds, string $sort, array $keywordItems, array $semanticRows): array
    {
        if ($sort === 'relevance') {
            return $hybridIds;
        }

        $meta = [];

        foreach ($keywordItems as $item) {
            $meta[(int) $item['id']] = [
                'base_price' => (float) ($item['base_price'] ?? 0),
                'created_at' => $item['created_at'] ?? null,
            ];
        }

        foreach ($semanticRows as $row) {
            $id = (int) ($row['product_id'] ?? 0);

            if ($id > 0 && ! isset($meta[$id])) {
                $meta[$id] = [
                    'base_price' => (float) ($row['base_price'] ?? 0),
                    'created_at' => $row['created_at'] ?? null,
                ];
            }
        }

        usort($hybridIds, static function (int $left, int $right) use ($sort, $meta): int {
            $leftMeta = $meta[$left] ?? ['base_price' => 0.0, 'created_at' => null];
            $rightMeta = $meta[$right] ?? ['base_price' => 0.0, 'created_at' => null];

            if ($sort === 'price_asc') {
                return [$leftMeta['base_price'], $left] <=> [$rightMeta['base_price'], $right];
            }

            if ($sort === 'price_desc') {
                return [$rightMeta['base_price'], $left] <=> [$leftMeta['base_price'], $right];
            }

            $createdCompare = strcmp((string) ($rightMeta['created_at'] ?? ''), (string) ($leftMeta['created_at'] ?? ''));

            return $createdCompare !== 0 ? $createdCompare : ($right <=> $left);
        });

        return $hybridIds;
    }

    private function normalizeSort(string $sort): string
    {
        $sort = strtolower(trim($sort));

        return in_array($sort, self::ALLOWED_SORTS, true) ? $sort : 'relevance';
    }

    private function normalizeFilters(array $filters): array
    {
        $categoryId = null;

        if (isset($filters['category_id']) && $filters['category_id'] !== '' && $filters['category_id'] !== null) {
            $categoryId = (int) $filters['category_id'];
        }

        $slug = isset($filters['category_slug']) ? trim((string) $filters['category_slug']) : '';

        if ($slug !== '') {
            $slugId = Category::query()->where('slug', $slug)->value('id');

            if ($slugId !== null) {
                $slugId = (int) $slugId;

                if ($categoryId !== null && $categoryId !== $slugId) {
                    $categoryId = -1;
                } else {
                    $categoryId = $slugId;
                }
            }
        }

        return $categoryId === null ? [] : ['category_id' => $categoryId];
    }

    private function isValidVector(array $vector): bool
    {
        $dimensions = (int) config('semantic-search.dimensions', 768);

        if ($dimensions <= 0 || count($vector) !== $dimensions) {
            return false;
        }

        foreach ($vector as $value) {
            if (! is_int($value) && ! is_float($value)) {
                return false;
            }

            if (! is_finite((float) $value)) {
                return false;
            }
        }

        return true;
    }
}
