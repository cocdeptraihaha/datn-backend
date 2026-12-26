<?php

namespace App\Services\Ai;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CategoryHierarchy;
use Illuminate\Support\Str;

/**
 * Resolve named catalog collections on the current tenant only. A model
 * never supplies a database ID. Categories have no activity flag; public
 * choices are those containing an active product directly or down-tree.
 */
final class AiStorefrontCategory
{
    private const MAX_CATALOG = 300;

    private const MAX_MODEL_CHOICES = 60;

    public function __construct(private readonly AiGuard $guard, private readonly AiStorefrontBudget $budgets) {}

    /** @return array<int, array{id:int,name:string,slug:string,parent_id:int|null}> */
    public function catalog(): array
    {
        // UNION de-duplicates ancestor visits (including legacy cycles).
        $rows = Category::query()->whereRaw('id IN ('.<<<'SQL'
WITH RECURSIVE public_categories(id) AS (
    SELECT category_id FROM products WHERE is_active = TRUE AND category_id IS NOT NULL
    UNION
    SELECT category.parent_id FROM categories AS category
    INNER JOIN public_categories AS child ON category.id = child.id
    WHERE category.parent_id IS NOT NULL
)
SELECT id FROM public_categories
SQL
            .')')
            ->select(['id', 'name', 'slug', 'parent_id'])
            ->orderBy('id')->limit(self::MAX_CATALOG)->get();

        $catalog = [];
        foreach ($rows as $row) {
            if (! $this->guard->fieldIsSafe($row->name) || ! $this->guard->fieldIsSafe($row->slug)
                || mb_strlen($row->name) > 120 || mb_strlen($row->slug) > 120) {
                continue;
            }

            $catalog[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'slug' => (string) $row->slug,
                'parent_id' => $row->parent_id === null ? null : (int) $row->parent_id,
            ];
        }

        return $catalog;
    }

    /** @param array<int, array{id:int,name:string,slug:string,parent_id:int|null}> $catalog */
    public function modelChoices(array $catalog): array
    {
        return array_map(fn (array $row): array => ['name' => $row['name'], 'slug' => $row['slug']], array_slice($catalog, 0, self::MAX_MODEL_CHOICES));
    }

    /** Re-check category exists in this tenant with at least one active descendant. */
    public function fresh(int $id): ?Category
    {
        $category = Category::query()->find($id);
        if (! $category instanceof Category
            || ! $this->guard->fieldIsSafe($category->name)
            || ! Product::query()->where('is_active', true)->whereRaw(CategoryHierarchy::productPredicate(), [$id])->exists()) {
            return null;
        }

        return $category;
    }

    /**
     * Exact normalized longest phrase wins if unique. A broad partial name
     * with competing branches or a mixed parent ("Quần & Chân váy") asks
     * the customer to choose, rather than extending the filter arbitrarily.
     *
     * @return array{category_id:int|null,residual:string,clarify:string|null}
     */
    public function resolve(string $query, array $catalog): array
    {
        $text = $this->normalize($query);
        $explicit = $this->contains($text, 'danh muc') || $this->contains($text, 'category');
        $matches = [];
        foreach ($catalog as $row) {
            foreach (array_unique([$this->normalize($row['name']), $this->normalize($row['slug'])]) as $alias) {
                if ($alias !== '' && $this->contains($text, $alias)) {
                    $matches[] = ['row' => $row, 'alias' => $alias];
                }
            }
        }

        if ($matches !== []) {
            usort($matches, fn (array $left, array $right): int => strlen($right['alias']) <=> strlen($left['alias']));
            $first = $matches[0];
            $residual = $this->remove($text, $first['alias']);
            $conflicts = [];
            foreach ($matches as $match) {
                if ($match['row']['id'] === $first['row']['id']) {
                    continue;
                }

                // The parent label embedded in one child phrase does not
                // conflict, but another distinct category mention does.
                if ($match['alias'] === $first['alias'] || $this->contains($residual, $match['alias'])) {
                    $conflicts[$match['row']['id']] = $match['row'];
                }
            }
            if ($conflicts !== []) {
                return $this->clarify(array_merge([$first['row']], array_values($conflicts)));
            }

            // A legacy "Quần" root may incorrectly include a skirt/dress
            // branch. Do not automatically include that branch for a bare
            // pants-type request; ask for a specific pants subcategory.
            if ($this->normalize($first['row']['name']) === 'quan' && $this->budgetsOnlyResidual($residual)) {
                $children = $this->descendants($first['row']['id'], $catalog);
                $pants = [];
                $mixed = false;
                foreach ($children as $child) {
                    $name = $this->normalize($child['name']);
                    if ($this->contains($name, 'quan')) {
                        $pants[] = $child;
                    } elseif ($this->contains($name, 'vay') || $this->contains($name, 'dam')) {
                        $mixed = true;
                    }
                }
                if ($mixed) {
                    return $this->clarify($pants);
                }
            }

            return [
                'category_id' => $first['row']['id'],
                'residual' => $this->removeCategoryWording($residual),
                'clarify' => null,
            ];
        }

        $term = $this->removeCategoryWording($text);
        $term = trim((string) preg_replace('/^(?:(?:toi|minh|em)\s+(?:muon|can)\s+)?(?:(?:tim|xem|goi y|cho xem|cho toi xem|browse|find|show)\s+)?(?:(?:cac|nhung)\s+)?/', '', $term));
        $partial = [];
        $mixed = [];
        if ($term !== '' && count(explode(' ', $term)) <= 5) {
            foreach ($catalog as $row) {
                $name = $this->normalize($row['name']);
                if ($this->contains($name, $term)) {
                    if (preg_match('/[&\/+]|(?:\b(?:và|and)\b)/iu', $row['name']) === 1) {
                        $mixed[] = $row;
                    } else {
                        $partial[] = $row;
                    }
                }
            }
        }

        if (count($partial) === 1) {
            return ['category_id' => $partial[0]['id'], 'residual' => '', 'clarify' => null];
        }
        if ($partial !== [] || $mixed !== []) {
            return $this->clarify($partial !== [] ? $partial : $mixed);
        }

        // Explicit collection wording and broad fashion types are not
        // silently widened to an unrelated product search when absent.
        if ($explicit || preg_match('/^(?:quan|ao|vay|dam|giay|dep|tui|phu kien)$/D', $term) === 1) {
            return $this->clarify([]);
        }

        return ['category_id' => null, 'residual' => $query, 'clarify' => null];
    }

    private function budgetsOnlyResidual(string $residual): bool
    {
        return $this->budgets->isCatalogOnly($this->removeCategoryWording($residual));
    }

    private function descendants(int $parent, array $catalog): array
    {
        $seen = [$parent => true];
        $descendants = [];
        do {
            $added = false;
            foreach ($catalog as $row) {
                if ($row['parent_id'] !== null && isset($seen[$row['parent_id']]) && ! isset($seen[$row['id']])) {
                    $seen[$row['id']] = true;
                    $descendants[] = $row;
                    $added = true;
                }
            }
        } while ($added);

        return $descendants;
    }

    private function clarify(array $choices): array
    {
        $names = array_values(array_unique(array_column(array_slice($choices, 0, 5), 'name')));
        $message = $names === []
            ? 'Tôi chưa tìm thấy danh mục đang có sản phẩm phù hợp. Bạn muốn xem danh mục nào trong cửa hàng?'
            : 'Bạn muốn lọc chính xác theo danh mục nào: '.implode(', ', $names).'?';

        return ['category_id' => null, 'residual' => '', 'clarify' => $message];
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }

    private function contains(string $text, string $phrase): bool
    {
        return $phrase !== '' && str_contains(' '.$text.' ', ' '.$phrase.' ');
    }

    private function remove(string $text, string $phrase): string
    {
        return trim((string) preg_replace('/(?<!\S)'.preg_quote($phrase, '/').'(?!\S)/', ' ', $text, 1));
    }

    private function removeCategoryWording(string $text): string
    {
        return trim((string) preg_replace('/\b(?:danh muc|category|thuoc danh muc|thuoc category)\b/', ' ', $text));
    }
}
