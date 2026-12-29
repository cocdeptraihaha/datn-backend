<?php

namespace App\Services\Search;

/** Bound price predicates for keyword and vector retrieval. Default remains base price. */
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
            $clauses[] = self::priceExpression(($filters['display_price'] ?? false) === true).' '.$operator.' ?';
            $bindings[] = $amount;
        }

        return ['clauses' => $clauses, 'bindings' => $bindings];
    }

    /** Storefront ProductCard shows the lowest active variant price, falling back to base. */
    public static function priceExpression(bool $displayPrice = false, bool $qualified = true): string
    {
        $product = $qualified ? 'p' : 'products';
        if (! $displayPrice) {
            return $product.'.base_price';
        }

        return 'COALESCE((SELECT MIN(price_variant.price) FROM product_variants price_variant'
            .' WHERE price_variant.product_id = '.$product.'.id AND price_variant.is_active = TRUE), '.$product.'.base_price)';
    }
}
