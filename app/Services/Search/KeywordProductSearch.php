<?php

namespace App\Services\Search;

use App\Services\Catalog\CategoryHierarchy;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class KeywordProductSearch
{
    private const SQLITE_FUNCTION = 'datn_search_normalize';

    public function __construct(private readonly SearchQueryNormalizer $normalizer) {}

    public function search(array $normalized, array $filters = []): array
    {
        $rawTokens = $normalized['tokens'] ?? [];
        $tokens = is_array($rawTokens) ? array_slice($rawTokens, 0, SearchQueryNormalizer::MAX_TOKENS) : [];
        $rawQuery = $normalized['ascii'] ?? '';
        $query = is_scalar($rawQuery) ? mb_substr((string) $rawQuery, 0, SearchQueryNormalizer::MAX_QUERY_LENGTH) : '';

        if ($tokens === []) {
            return ['items' => [], 'ids' => [], 'exact_sku_ids' => [], 'exact_name_ids' => []];
        }

        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            $this->registerSqliteNormalizer($connection);
        }

        $bindings = [];
        $baseText = "(p.name || ' ' || COALESCE(p.brand, '') || ' ' || COALESCE(c.name, '') || ' ' || COALESCE(v.sku, ''))";
        $searchExpression = $this->normalizeSqlExpression($connection, $baseText);

        $inner = <<<SQL
SELECT p.id AS id,
       p.name AS name,
       p.brand AS brand,
       p.base_price AS base_price,
       p.created_at AS created_at,
       c.name AS category_name,
       v.sku AS sku,
       {$searchExpression} AS search_text
FROM products p
LEFT JOIN categories c ON c.id = p.category_id
LEFT JOIN product_variants v ON v.product_id = p.id AND v.is_active = TRUE
WHERE p.is_active = TRUE
SQL;

        if (isset($filters['category_id'])) {
            $inner .= ' AND '.CategoryHierarchy::productPredicate(qualified: true, rootCount: count((array) $filters['category_id']));
            array_push($bindings, ...(array) $filters['category_id']);
        }

        $price = ProductPriceFilter::qualified($filters);
        if ($price['clauses'] !== []) {
            $inner .= ' AND '.implode(' AND ', $price['clauses']);
            $bindings = array_merge($bindings, $price['bindings']);
        }

        $clauses = [];
        foreach ($tokens as $token) {
            $clauses[] = 'matched.search_text LIKE ?';
            $bindings[] = '%'.$token.'%';
        }

        $sql = "SELECT matched.id, matched.name, matched.brand, matched.base_price, matched.created_at, matched.category_name, matched.sku FROM ({$inner}) AS matched WHERE ".implode(' AND ', $clauses);

        $rows = $connection->select($sql, $bindings);

        $grouped = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;

            if (! isset($grouped[$id])) {
                $grouped[$id] = [
                    'id' => $id,
                    'name' => (string) $row->name,
                    'brand' => $row->brand !== null ? (string) $row->brand : '',
                    'category' => $row->category_name !== null ? (string) $row->category_name : '',
                    'base_price' => (float) $row->base_price,
                    'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
                    'skus' => [],
                ];
            }

            $sku = $row->sku !== null ? trim((string) $row->sku) : '';

            if ($sku !== '') {
                $grouped[$id]['skus'][$this->normalizer->toAscii($sku)] = true;
            }
        }

        $items = [];
        foreach ($grouped as $candidate) {
            $name = trim($this->normalizer->toAscii($candidate['name']));
            $brand = trim($this->normalizer->toAscii($candidate['brand']));
            $category = trim($this->normalizer->toAscii($candidate['category']));
            $skus = array_keys($candidate['skus']);

            $exactSku = $query !== '' && in_array($query, $skus, true);
            $exactName = $query !== '' && $name === $query;
            $score = 0;

            if ($exactSku) {
                $score += 1000000;
            }

            if ($exactName) {
                $score += 500000;
            }

            if ($query !== '') {
                if (str_starts_with($name, $query)) {
                    $score += 30000;
                }

                if (str_contains($name, $query)) {
                    $score += 15000;
                }

                if (str_contains($brand, $query)) {
                    $score += 4000;
                }

                if (str_contains($category, $query)) {
                    $score += 3000;
                }

                foreach ($skus as $sku) {
                    if (str_contains($sku, $query)) {
                        $score += 8000;
                        break;
                    }
                }
            }

            foreach ($tokens as $token) {
                if (str_contains($name, $token)) {
                    $score += 1000;
                }

                if (str_contains($brand, $token)) {
                    $score += 250;
                }

                if (str_contains($category, $token)) {
                    $score += 200;
                }

                if ($skus !== [] && str_contains(implode(' ', $skus), $token)) {
                    $score += 500;
                }
            }

            $items[] = [
                'id' => $candidate['id'],
                'name' => $candidate['name'],
                'base_price' => $candidate['base_price'],
                'created_at' => $candidate['created_at'],
                'exact_sku' => $exactSku,
                'exact_name' => $exactName,
                'score' => $score,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            return [$right['score'], $left['id']] <=> [$left['score'], $right['id']];
        });

        $exactSkuIds = [];
        $exactNameIds = [];

        foreach ($items as $item) {
            if ($item['exact_sku']) {
                $exactSkuIds[] = $item['id'];
            }

            if ($item['exact_name']) {
                $exactNameIds[] = $item['id'];
            }
        }

        return [
            'items' => $items,
            'ids' => array_column($items, 'id'),
            'exact_sku_ids' => $exactSkuIds,
            'exact_name_ids' => $exactNameIds,
        ];
    }

    private function normalizeSqlExpression(Connection $connection, string $baseText): string
    {
        $driver = $connection->getDriverName();

        if ($driver === 'sqlite') {
            return self::SQLITE_FUNCTION.'('.$baseText.')';
        }

        if ($driver === 'pgsql') {
            $from = '';
            $to = '';
            $delete = '';

            foreach ($this->normalizer->map() as $char => $replacement) {
                if ($replacement === '') {
                    $delete .= $char;

                    continue;
                }

                $from .= $char;
                $to .= $replacement;
            }

            $from .= $delete;

            return "TRANSLATE(LOWER({$baseText}), '".$this->quoteSqlLiteral($from)."', '".$this->quoteSqlLiteral($to)."')";
        }

        return 'LOWER('.$baseText.')';
    }

    private function registerSqliteNormalizer(Connection $connection): void
    {
        $pdo = $connection->getPdo();

        // This method is called only for an active SQLite PDO connection.
        $pdo->sqliteCreateFunction(
            self::SQLITE_FUNCTION,
            fn ($value): string => $this->normalizer->toAscii((string) $value),
            1,
        );
    }

    private function quoteSqlLiteral(string $value): string
    {
        return str_replace("'", "''", $value);
    }
}
