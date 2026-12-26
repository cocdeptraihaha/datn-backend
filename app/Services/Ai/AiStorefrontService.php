<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use App\Models\Product;
use App\Services\Catalog\CategoryHierarchy;
use App\Services\Catalog\RelatedProductService;
use App\Services\Search\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AiStorefrontService
{
    private const CARD_LIMIT = 8;

    public function __construct(
        private readonly AiGuard $guard,
        private readonly GeminiClient $client,
        private readonly AiIntentClassifier $classifier,
        private readonly ProductSearchService $search,
        private readonly RelatedProductService $related,
        private readonly AiStorefrontBudget $budgets,
        private readonly AiStorefrontFollowup $followups,
        private readonly AiStorefrontCategory $categories,
    ) {}

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null, _context?: array{query:string, budget:array{min_price:?int,max_price:?int,min_exclusive:bool,max_exclusive:bool},category_id:?int}}
     */
    public function chat(string $message, ?array $context = null, bool $contextInvalid = false): array
    {
        $parsed = $this->budgets->parse($message);
        $pureBudget = ($parsed['valid'] ?? false) && $this->budgets->isCatalogOnly($parsed['query']);
        $refusal = $this->guard->rejectLocally($message, 'storefront');

        // Exempt only a strict, standalone, safe amount (e.g. "350k")
        // from nonsense detection; mixed input and PII remain refused.
        if ($refusal !== null && ! ($pureBudget && ($parsed['bare'] ?? false) && $this->guard->fieldIsSafe($message))) {
            return $this->refuse($refusal);
        }
        if ($parsed !== null && ! $parsed['valid']) {
            return $this->invalidBudget();
        }

        $followup = $this->followups->parse($message);
        if ($followup !== null) {
            return $this->followupAnswer($followup, $context);
        }

        $filter = $parsed === null ? AiStorefrontBudget::filter() : $parsed['filter'];
        $assumed = (bool) ($parsed['assumed_lower'] ?? false);

        if ($pureBudget) {
            $query = '';
            $categoryId = null;
            // A bare new bound refines the previous product/category search;
            // "tìm sản phẩm..." explicitly starts a shop-wide search.
            if ($parsed['query'] === '') {
                if ($contextInvalid || ($context !== null && $this->contextProducts($context) === null)) {
                    return $this->missingContext();
                }
                if ($context !== null) {
                    $query = $context['query'];
                    $categoryId = $context['category_id'];
                    $filter = $this->refinePrice($filter, $context['budget']);
                    if (! AiStorefrontBudget::validFilter($filter)) {
                        return $this->invalidBudget();
                    }
                }
            }

            return $this->searchAnswer($query, $filter, $categoryId, $assumed, true);
        }

        if (AiShortcutCatalog::isStorefrontCompare($message)) {
            return $this->compareAnswer([]);
        }

        // Category-only shopping (including "quần trên 200k") is local.
        // Named compare/similar requests still use the existing classifier.
        $catalog = $this->categories->catalog();
        $isProductReference = preg_match('/\b(?:so sanh|compare|tuong tu|similar)\b/', Str::lower(Str::ascii($message))) === 1;
        $category = $isProductReference
            ? ['category_id' => null, 'residual' => $message, 'clarify' => null]
            : $this->categories->resolve($parsed['query'] ?? $message, $catalog);
        if ($category['clarify'] !== null) {
            return $this->refuse($category['clarify']);
        }
        $categoryId = $category['category_id'];

        if ($categoryId !== null && $this->budgets->isCatalogOnly($category['residual'])) {
            return $this->searchAnswer('', $filter, $categoryId, $assumed, true);
        }

        if (! $this->client->configured()) {
            throw new AiUnavailableException;
        }

        $intent = $this->classifier->classifyStorefront($message, $this->categories->modelChoices($catalog));

        if ($intent['topic'] === 'product_search') {
            // The parsed user text, not the model, supplies bounds and category.
            // Without explicit comparison syntax, an inclusive max is allowed
            // only when the customer actually stated exactly that amount.
            if ($parsed === null) {
                if ($intent['min_price'] !== null
                    || ($intent['max_price'] !== null && ! $this->budgets->matchesModelAmount($message, $intent['max_price']))) {
                    return $this->invalidBudget();
                }
                $filter = AiStorefrontBudget::filter(null, $intent['max_price']);
            }

            if ($intent['category_slug'] !== null && $categoryId === null) {
                // A model slug is never converted into a category filter
                // unless the customer's text already resolved that category.
                return $this->refuse('Bạn muốn lọc theo danh mục cụ thể nào? Vui lòng cho biết tên danh mục trong cửa hàng.');
            }

            if ($intent['query'] === '') {
                // Do not widen a non-browsing intent after a model omission.
                return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
            }

            return $this->searchAnswer($intent['query'], $filter, $categoryId, $assumed);
        }

        return match ($intent['topic']) {
            'product_compare' => $this->compareAnswer($intent['product_refs']),
            'product_similar' => $this->similarAnswer($intent['product_refs']),
            'ambiguous' => $this->refuse(AiGuard::REFUSAL_AMBIGUOUS),
            default => $this->refuse(AiGuard::REFUSAL_STOREFRONT),
        };
    }

    private function invalidBudget(): array
    {
        return $this->refuse('Vui lòng nhập mức giá VND hợp lệ, ví dụ trên 200k, dưới 350k hoặc từ 500k đến 1 triệu (giá nhỏ nhất không lớn hơn giá lớn nhất).');
    }

    /** Preserve the opposite bound for contextual one-sided refinement only. */
    private function refinePrice(array $filter, array $previous): array
    {
        if (! AiStorefrontBudget::hasBound($filter)) {
            return $filter; // explicit clear: both nullable bounds become unbounded
        }
        if ($filter['min_price'] === null) {
            $filter['min_price'] = $previous['min_price'];
            $filter['min_exclusive'] = $previous['min_exclusive'];
        } elseif ($filter['max_price'] === null) {
            $filter['max_price'] = $previous['max_price'];
            $filter['max_exclusive'] = $previous['max_exclusive'];
        }

        return $filter;
    }

    /** Re-load each ordered ID from this tenant's active catalog; never shift positions after a deletion. */
    private function contextProducts(array $context): ?array
    {
        $ids = $context['ids'];
        $categoryId = $context['category_id'];
        if ($categoryId !== null && $this->categories->fresh($categoryId) === null) {
            return null;
        }
        $builder = Product::query()->where('is_active', true)->whereIn('id', $ids);
        $this->applyCategory($builder, $categoryId);
        $loaded = $builder->with(['thumbnail.media', 'images.media', 'category'])->get()->keyBy('id');

        if ($loaded->count() !== count($ids)) {
            return null;
        }

        return array_map(fn (int $id): Product => $loaded->get($id), $ids);
    }

    private function missingContext(): array
    {
        return $this->refuse('Tôi chưa có danh sách sản phẩm gần đây còn hiệu lực. Vui lòng tìm lại sản phẩm hoặc cho biết tên cụ thể.');
    }

    private function followupAnswer(array $followup, ?array $context): array
    {
        if ($context === null || ($products = $this->contextProducts($context)) === null) {
            return $followup['action'] === 'compare' ? $this->compareAnswer([]) : $this->missingContext();
        }

        if ($followup['action'] === 'cheaper') {
            // Compare against the cheapest current result, not a stale
            // browser price. Currency input stays in whole dong.
            $lowest = min(array_map(fn (Product $product): float => (float) $product->base_price, $products));
            $amount = (int) floor($lowest);
            $prior = $context['budget'];
            $budget = AiStorefrontBudget::filter($prior['min_price'], $amount, $prior['min_exclusive'], $lowest === (float) $amount);
            $query = $context['query'];
            $categoryId = $context['category_id'];
            if ($query === '' && $categoryId === null && ! AiStorefrontBudget::hasBound($prior)) {
                $categories = array_unique(array_map(fn (Product $product): ?int => $product->category_id === null ? null : (int) $product->category_id, $products));
                if (count($categories) !== 1 || $categories[0] === null || $this->categories->fresh($categories[0]) === null) {
                    return $this->refuse('Bạn muốn tìm sản phẩm rẻ hơn thuộc danh mục nào? Vui lòng cho biết tên hoặc loại sản phẩm.');
                }
                $categoryId = $categories[0];
            }

            if ($prior['max_price'] !== null && ($prior['max_price'] < $budget['max_price']
                || ($prior['max_price'] === $budget['max_price'] && $prior['max_exclusive']))) {
                $budget['max_price'] = $prior['max_price'];
                $budget['max_exclusive'] = $prior['max_exclusive'];
            }

            if (! AiStorefrontBudget::validFilter($budget)) {
                return [
                    'kind' => 'empty',
                    'answer' => 'Không có khoảng giá thấp hơn mà vẫn đáp ứng giới hạn giá tối thiểu trước đó.',
                    'products' => [],
                    'topic' => 'product_search',
                ];
            }

            return $this->searchAnswer($query, $budget, $categoryId, false, true);
        }

        $positions = $followup['positions'];
        $required = $followup['action'] === 'compare' ? 2 : 1;
        if ($positions === []) {
            if (count($products) !== $required) {
                return $this->refuse($required === 2
                    ? 'Bạn muốn so sánh hai sản phẩm nào? Ví dụ: So sánh cái thứ nhất và thứ hai.'
                    : 'Bạn muốn chọn sản phẩm thứ mấy trong danh sách?');
            }
            $positions = range(1, $required);
        }

        $selected = [];
        foreach ($positions as $position) {
            if (! isset($products[$position - 1])) {
                return $this->refuse('Số thứ tự sản phẩm không có trong danh sách gần đây. Vui lòng chọn lại.');
            }
            $selected[(int) $products[$position - 1]->id] = $products[$position - 1];
        }
        $selected = array_values($selected);
        if (count($selected) !== $required) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }

        $result = match ($followup['action']) {
            'compare' => $this->compareProducts($selected),
            'similar' => $this->similarFrom($selected[0], $context['budget'], $context['category_id']),
            default => [
                'kind' => 'answer',
                'answer' => $this->label($selected[0]->name, (int) $selected[0]->id).' có giá niêm yết '.$this->price((float) $selected[0]->base_price).'.',
                'products' => [$this->card($selected[0])],
                'topic' => 'product_selection',
            ],
        };

        return $this->remember($result, $context['query'], $context['budget'], $context['category_id']);
    }

    private function remember(array $result, string $query, array $budget, ?int $categoryId = null): array
    {
        if ($result['kind'] === 'answer' && $result['products'] !== []) {
            $result['_context'] = ['query' => $query, 'budget' => $budget, 'category_id' => $categoryId];
        }

        return $result;
    }

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function searchAnswer(string $query, array $budget, ?int $categoryId = null, bool $assumed = false, bool $explicitBrowse = false): array
    {
        if (! $explicitBrowse && $query === '' && ! AiStorefrontBudget::hasBound($budget) && $categoryId === null) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }
        if (! AiStorefrontBudget::validFilter($budget)) {
            return $this->invalidBudget();
        }
        $category = $categoryId === null ? null : $this->categories->fresh($categoryId);
        if ($categoryId !== null && $category === null) {
            return $this->refuse('Danh mục này không còn sản phẩm đang bán. Vui lòng chọn danh mục khác.');
        }

        $products = $this->findMatchingProducts($query, $budget, $categoryId);
        $parts = [];
        if ($category !== null) {
            $parts[] = 'danh mục '.$this->guard->sanitizeUntrusted($category->name);
        }
        if ($budget['min_price'] !== null) {
            $parts[] = 'giá niêm yết '.($budget['min_exclusive'] ? 'trên ' : 'từ ').$this->price((float) $budget['min_price']);
        }
        if ($budget['max_price'] !== null) {
            $parts[] = 'giá niêm yết '.($budget['max_exclusive'] ? 'dưới ' : 'không quá ').$this->price((float) $budget['max_price']);
        }
        $description = $parts === [] ? '' : "\n\nBộ lọc:\n".AiAnswerText::bullets($parts);
        $assumption = $assumed ? "\n\nTôi hiểu mức đầu là nghìn đồng (".$this->price((float) $budget['min_price']).').' : '';

        if ($products === []) {
            return [
                'kind' => 'empty',
                'answer' => 'Tôi chưa tìm thấy sản phẩm phù hợp.'.$description.$assumption,
                'products' => [],
                'topic' => 'product_search',
            ];
        }

        $cards = array_map(fn (Product $product): array => $this->card($product), $products);
        $items = array_map(fn (array $card): string => $card['name'].' ('.$this->price($card['price']).')', $cards);

        return $this->remember([
            'kind' => 'answer',
            'answer' => 'Tôi tìm thấy '.count($cards).' sản phẩm phù hợp.'.$description.$assumption."\n\nSản phẩm:\n".AiAnswerText::numbered($items),
            'products' => $cards,
            'topic' => 'product_search',
        ], $query, $budget, $categoryId);
    }

    /**
     * @param  array<int, string>  $refs
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function compareAnswer(array $refs): array
    {
        if (count($refs) < 2) {
            return [
                'kind' => 'answer',
                'answer' => AiShortcutCatalog::STOREFRONT_COMPARE_CLARIFICATION,
                'products' => [],
                'topic' => 'product_compare',
            ];
        }

        $products = [];
        $seen = [];

        foreach (array_slice($refs, 0, 3) as $ref) {
            $product = $this->resolveProduct($ref);

            if (! $product instanceof Product) {
                return $this->refuse('Xin lỗi, tôi không tìm thấy đủ sản phẩm để so sánh trong cửa hàng.');
            }

            if (! isset($seen[(int) $product->id])) {
                $seen[(int) $product->id] = true;
                $products[] = $product;
            }
        }

        if (count($products) < 2) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }

        return $this->remember($this->compareProducts($products), '', AiStorefrontBudget::filter());
    }

    /** @param array<int, Product> $products */
    private function compareProducts(array $products): array
    {
        $cards = array_map(fn (Product $product): array => $this->card($product), $products);
        $parts = [];

        foreach ($products as $product) {
            $label = $this->label($product->name, (int) $product->id);
            $detail = $label.' — giá '.$this->price((float) $product->base_price);

            $brand = $this->guard->sanitizeUntrusted($product->brand, 60);
            if ($brand !== '') {
                $detail .= '; thương hiệu '.$brand;
            }

            $category = $this->guard->sanitizeUntrusted($product->category?->name, 60);
            if ($category !== '') {
                $detail .= '; danh mục '.$category;
            }

            $parts[] = $detail;
        }

        return [
            'kind' => 'answer',
            'answer' => "So sánh sản phẩm:\n\n".AiAnswerText::numbered($parts),
            'products' => $cards,
            'topic' => 'product_compare',
        ];
    }

    /**
     * @param  array<int, string>  $refs
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function similarAnswer(array $refs): array
    {
        if ($refs === []) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }

        $source = $this->resolveProduct($refs[0]);

        if (! $source instanceof Product) {
            return $this->refuse('Xin lỗi, tôi không tìm thấy sản phẩm để gợi ý tương tự trong cửa hàng.');
        }

        return $this->remember($this->similarFrom($source, AiStorefrontBudget::filter()), '', AiStorefrontBudget::filter());
    }

    private function similarFrom(Product $source, array $budget, ?int $categoryId = null): array
    {
        $ids = array_values(array_filter(array_unique(array_map(
            fn (array $row): int => (int) ($row['id'] ?? 0),
            $this->related->related($source, ! AiStorefrontBudget::hasBound($budget) && $categoryId === null ? 4 : RelatedProductService::MAX_LIMIT),
        )), fn (int $id): bool => $id > 0 && $id !== (int) $source->id));

        $builder = Product::query()->where('is_active', true)->whereIn('id', $ids);
        $this->applyBudget($builder, $budget);
        $this->applyCategory($builder, $categoryId);
        $active = $builder->with(['thumbnail.media', 'images.media'])->get()->keyBy('id');

        $cards = [];
        foreach ($ids as $id) {
            $product = $active->get($id);
            if ($product instanceof Product) {
                $cards[] = $this->card($product);
                if (count($cards) >= 4) {
                    break;
                }
            }
        }

        if ($cards === []) {
            return [
                'kind' => 'empty',
                'answer' => 'Tôi chưa tìm thấy sản phẩm tương tự trong cửa hàng.',
                'products' => [],
                'topic' => 'product_similar',
            ];
        }

        $items = array_map(
            fn (array $card): string => $card['name'].' ('.$this->price($card['price']).')',
            $cards,
        );

        return [
            'kind' => 'answer',
            'answer' => 'Một số sản phẩm tương tự '.$this->label($source->name, (int) $source->id).":\n\n".AiAnswerText::numbered($items),
            'products' => $cards,
            'topic' => 'product_similar',
        ];
    }

    /**
     * @return array<int, Product>
     */
    private function findMatchingProducts(string $query, array $budget, ?int $categoryId): array
    {
        $relations = ['thumbnail.media', 'images.media'];

        if ($query === '') {
            $builder = Product::query()->where('is_active', true);
            $this->applyBudget($builder, $budget);
            $this->applyCategory($builder, $categoryId);

            return $builder->with($relations)
                ->orderBy('base_price')
                ->orderBy('id')
                ->limit(self::CARD_LIMIT)
                ->get()
                ->all();
        }

        // Filter the complete ranked candidate list before taking 8 cards;
        // expensive products at the front must not hide affordable matches.
        $result = $this->search->rank($query, array_merge($budget, $categoryId === null ? [] : ['category_id' => $categoryId]));
        $ids = array_values(array_unique(array_map('intval', $result['ids'] ?? [])));
        $ordered = [];

        foreach (array_chunk($ids, 250) as $chunk) {
            $builder = Product::query()
                ->where('is_active', true)
                ->whereIn('id', $chunk);
            $this->applyBudget($builder, $budget);
            $this->applyCategory($builder, $categoryId);
            $loaded = $builder->with($relations)->get()->keyBy('id');

            foreach ($chunk as $id) {
                $product = $loaded->get($id);
                if ($product instanceof Product) {
                    $ordered[] = $product;
                }
                if (count($ordered) >= self::CARD_LIMIT) {
                    return $ordered;
                }
            }
        }

        return $ordered;
    }

    /** @param Builder<Product> $builder */
    private function applyBudget(Builder $builder, array $budget): void
    {
        if ($budget['min_price'] !== null) {
            $builder->where('base_price', $budget['min_exclusive'] ? '>' : '>=', $budget['min_price']);
        }
        if ($budget['max_price'] !== null) {
            $builder->where('base_price', $budget['max_exclusive'] ? '<' : '<=', $budget['max_price']);
        }
    }

    /** @param Builder<Product> $builder */
    private function applyCategory(Builder $builder, ?int $categoryId): void
    {
        if ($categoryId !== null) {
            $builder->whereRaw(CategoryHierarchy::productPredicate(), [$categoryId]);
        }
    }

    private function resolveProduct(string $ref): ?Product
    {
        $ref = trim($ref);

        if ($ref === '') {
            return null;
        }

        $base = fn (): Builder => Product::query()
            ->where('is_active', true)
            ->with(['thumbnail.media', 'images.media', 'category']);

        if (ctype_digit($ref)) {
            $byId = $base()->whereKey((int) $ref)->first();
            if ($byId instanceof Product) {
                return $byId;
            }
        }

        $bySlug = $base()->where('slug', $ref)->first();
        if ($bySlug instanceof Product) {
            return $bySlug;
        }

        $lower = mb_strtolower($ref);
        $byName = $base()->whereRaw('LOWER(name) = ?', [$lower])->first();
        if ($byName instanceof Product) {
            return $byName;
        }

        $term = '%'.str_replace(['%', '_'], '', $lower).'%';
        $byLike = $base()->whereRaw('LOWER(name) LIKE ?', [$term])->orderBy('id')->first();
        if ($byLike instanceof Product) {
            return $byLike;
        }

        $ids = $this->search->search($ref, [], 'relevance', 1, 1, false)['ids'] ?? [];

        if ($ids !== []) {
            $bySearch = $base()->whereKey((int) $ids[0])->first();
            if ($bySearch instanceof Product) {
                return $bySearch;
            }
        }

        return null;
    }

    /**
     * @return array{id: int, slug: string, name: string, price: float, image_url: string|null}
     */
    private function card(Product $product): array
    {
        $imageUrl = null;
        foreach ([$product->thumbnail?->media, $product->images->first()?->media] as $media) {
            if ($media !== null && $media->url !== '') {
                $imageUrl = $media->url;
                break;
            }
        }

        return [
            'id' => (int) $product->id,
            'slug' => (string) $product->slug,
            'name' => $this->label($product->name, (int) $product->id),
            'price' => round((float) $product->base_price, 2),
            'image_url' => $imageUrl,
        ];
    }

    private function label(?string $name, int $id): string
    {
        $label = $this->guard->sanitizeUntrusted($name, 120);

        return $label !== '' ? $label : 'Sản phẩm #'.$id;
    }

    private function price(float $price): string
    {
        return number_format($price, 0, ',', '.').' ₫';
    }

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function refuse(string $answer): array
    {
        return [
            'kind' => 'refusal',
            'answer' => $answer,
            'products' => [],
            'topic' => null,
        ];
    }
}
