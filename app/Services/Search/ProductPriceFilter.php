<?php

namespace App\Services\Search;

/** Parameter-bound optional base-price limits, shared by keyword and vector retrieval. */
final class ProductPriceFilter
{
    /** @return array{clauses:array<int,string>,bindings:array<int,int>} */
    public static function qualified(array $filters): array
    {
        $clauses = [];
        $bindings = [];

        foreach (['min', 'max'] as $side) {
            $amount = $filters[$side.'_price'] ?? null;
            $exclusive = $filters[$side.'_exclusive'] ?? false;
            if (! is_bool($exclusive) || ($amount === null && $exclusive)
                || ($amount !== null && (! is_int($amount) || $amount < 0 || $amount > 1000000000000))) {
                return ['clauses' => ['1 = 0'], 'bindings' => []];
            }
            if ($amount === null) {
                continue;
            }

            $operator = $side === 'min' ? ($exclusive ? '>' : '>=') : ($exclusive ? '<' : '<=');
            $clauses[] = 'p.base_price '.$operator.' ?';
            $bindings[] = $amount;
        }

        return ['clauses' => $clauses, 'bindings' => $bindings];
    }
}
