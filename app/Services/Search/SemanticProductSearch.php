<?php

namespace App\Services\Search;

use App\Services\Catalog\CategoryHierarchy;
use Illuminate\Support\Facades\DB;

class SemanticProductSearch
{
    public function search(array $queryVector, array $filters = [], ?int $limit = null): array
    {
        $queryVector = $this->normalizeVector($queryVector);

        if ($queryVector === null) {
            return [];
        }

        $limit = $limit ?? (int) config('semantic-search.candidates', 50);
        $limit = max(1, $limit);

        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql') {
            return $this->searchPostgres($connection, $queryVector, $filters, $limit);
        }

        return $this->searchPortable($connection, $queryVector, $filters, $limit);
    }

    private function searchPostgres($connection, array $queryVector, array $filters, int $limit): array
    {
        $vector = json_encode($queryVector, JSON_PRESERVE_ZERO_FRACTION);

        $where = ['p.is_active = TRUE', 'pe.model_version = ?'];
        $whereBindings = [$this->modelVersion()];

        if (isset($filters['category_id'])) {
            $where[] = CategoryHierarchy::productPredicate(qualified: true, rootCount: count((array) $filters['category_id']));
            array_push($whereBindings, ...(array) $filters['category_id']);
        }

        $price = ProductPriceFilter::qualified($filters);
        $where = array_merge($where, $price['clauses']);
        $whereBindings = array_merge($whereBindings, $price['bindings']);
        $whereSql = implode(' AND ', $where);

        $sql = <<<SQL
SELECT pe.product_id AS product_id,
       1 - (pe.embedding OPERATOR(public.<=>) CAST(? AS public.vector)) AS similarity,
       p.base_price AS base_price,
       p.created_at AS created_at
FROM product_embeddings pe
INNER JOIN products p ON p.id = pe.product_id
WHERE {$whereSql}
ORDER BY pe.embedding OPERATOR(public.<=>) CAST(? AS public.vector) ASC, pe.product_id ASC
LIMIT {$limit}
SQL;

        $bindings = array_merge([$vector], $whereBindings, [$vector]);

        $rows = $connection->select($sql, $bindings);

        return array_map(fn ($row): array => [
            'product_id' => (int) $row->product_id,
            'similarity' => (float) $row->similarity,
            'base_price' => (float) $row->base_price,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
        ], $rows);
    }

    private function searchPortable($connection, array $queryVector, array $filters, int $limit): array
    {
        $sql = <<<'SQL'
SELECT pe.product_id AS product_id,
       pe.embedding AS embedding,
       p.base_price AS base_price,
       p.created_at AS created_at
FROM product_embeddings pe
INNER JOIN products p ON p.id = pe.product_id
WHERE p.is_active = TRUE
  AND pe.model_version = ?
SQL;

        $bindings = [$this->modelVersion()];

        if (isset($filters['category_id'])) {
            $sql .= ' AND '.CategoryHierarchy::productPredicate(qualified: true, rootCount: count((array) $filters['category_id']));
            array_push($bindings, ...(array) $filters['category_id']);
        }

        $price = ProductPriceFilter::qualified($filters);
        if ($price['clauses'] !== []) {
            $sql .= ' AND '.implode(' AND ', $price['clauses']);
            $bindings = array_merge($bindings, $price['bindings']);
        }

        $rows = $connection->select($sql, $bindings);
        $scored = [];

        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->embedding, true);

            if (! is_array($decoded)) {
                continue;
            }

            $embedding = $this->normalizeVector($decoded);

            if ($embedding === null) {
                continue;
            }

            $similarity = $this->cosineSimilarity($queryVector, $embedding);

            if ($similarity === null) {
                continue;
            }

            $scored[] = [
                'product_id' => (int) $row->product_id,
                'similarity' => $similarity,
                'base_price' => (float) $row->base_price,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ];
        }

        usort($scored, static function (array $left, array $right): int {
            return [$right['similarity'], $left['product_id']] <=> [$left['similarity'], $right['product_id']];
        });

        return array_slice($scored, 0, $limit);
    }

    /**
     * @return array<int, float>|null
     */
    private function normalizeVector(array $vector): ?array
    {
        $dimensions = (int) config('semantic-search.dimensions', 768);

        if ($dimensions <= 0 || ! array_is_list($vector) || count($vector) !== $dimensions) {
            return null;
        }

        $normalized = [];
        $norm = 0.0;

        foreach ($vector as $value) {
            if (! is_int($value) && ! is_float($value)) {
                return null;
            }

            $component = (float) $value;

            if (! is_finite($component)) {
                return null;
            }

            $normalized[] = $component;
            $norm += $component * $component;
        }

        if ($norm <= 0.0) {
            return null;
        }

        return $normalized;
    }

    private function cosineSimilarity(array $left, array $right): ?float
    {
        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;

        foreach ($left as $index => $value) {
            if (is_int($value) || is_float($value)) {
                $a = (float) $value;
            } else {
                return null;
            }

            if (is_int($right[$index]) || is_float($right[$index])) {
                $b = (float) $right[$index];
            } else {
                return null;
            }

            if (! is_finite($a) || ! is_finite($b)) {
                return null;
            }

            $dot += $a * $b;
            $leftNorm += $a * $a;
            $rightNorm += $b * $b;
        }

        if ($leftNorm <= 0.0 || $rightNorm <= 0.0) {
            return null;
        }

        return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
    }

    private function modelVersion(): string
    {
        return (string) config('semantic-search.model', 'embeddinggemma-300m-q4');
    }
}
