<?php

namespace App\Services\Catalog;

use App\Models\Category;

/**
 * Product collection filters include the selected category and every descendant.
 * All queries execute on the current tenant connection.
 */
final class CategoryHierarchy
{
    /**
     * Resolve the same category_id/category_slug intersection for browse and search.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function resolveFilter(array $filters): ?int
    {
        $categoryId = isset($filters['category_id']) && $filters['category_id'] !== ''
            ? (int) $filters['category_id']
            : null;
        $slug = isset($filters['category_slug']) ? trim((string) $filters['category_slug']) : '';

        if ($slug !== '') {
            $slugId = Category::query()->where('slug', $slug)->value('id');

            if ($slugId !== null) {
                $slugId = (int) $slugId;

                // Conflicting explicit filters still cannot match any product.
                return $categoryId !== null && $categoryId !== $slugId ? -1 : $slugId;
            }
        }

        return $categoryId;
    }

    /**
     * Bind the selected root ID as the only parameter. UNION (rather than
     * UNION ALL) visits each category once, even for a malformed legacy cycle.
     * PostgreSQL and SQLite both support recursive CTEs in an IN subquery.
     */
    public static function productPredicate(bool $qualified = false, int $rootCount = 1): string
    {
        $column = $qualified ? 'p.category_id' : 'category_id';

        $placeholders = implode(',', array_fill(0, max(1, $rootCount), '?'));

        return $column.' IN ('.<<<SQL
WITH RECURSIVE category_descendants(id) AS (
    SELECT id FROM categories WHERE id IN ({$placeholders})
    UNION
    SELECT child.id
    FROM categories AS child
    INNER JOIN category_descendants AS ancestor ON child.parent_id = ancestor.id
)
SELECT id FROM category_descendants
SQL
            .')';
    }
}
