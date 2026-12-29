<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use App\Models\Product;
use App\Services\Catalog\CategoryHierarchy;
use App\Services\Catalog\RelatedProductService;
use App\Services\Search\ProductPriceFilter;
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
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null, _context?: array{query:string, budget:array{min_price:?int,max_price:?int,min_exclusive:bool,max_exclusive:bool},category_id:int|array<int,int>|null}}
     */
    public function chat(string $message, ?array $context = null, bool $contextInvalid = false): array
    {
        $shoppingMessage = $this->categories->switchTarget($message);
        $parsed = $this->budgets->parse($shoppingMessage);
        $contextualBudget = ($parsed['valid'] ?? false) && $this->isContextualBudget($parsed['query']);
        $pureBudget = ($parsed['valid'] ?? false) && ($contextualBudget || $this->budgets->isCatalogOnly($parsed['query']));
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
        $assumed = ($parsed['assumed_lower'] ?? false)
            ? $filter['min_price']
            : (($parsed['assumed_upper'] ?? false) ? $filter['max_price'] : null);

        if ($pureBudget) {
            $query = '';
            $categoryId = null;
            // A bare new bound refines the previous product/category search;
            // "tìm sản phẩm..." explicitly starts a shop-wide search.
            if ($contextualBudget) {
                if ($contextInvalid) {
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
            : $this->categories->resolve($parsed['query'] ?? $shoppingMessage, $catalog);
        if ($category['clarify'] !== null) {
            return $this->refuse($category['clarify']);
        }
        $categoryId = $category['category_id'];
        $sameBudget = $categoryId !== null && $parsed === null && $this->categories->requestsSameBudget($category['residual']);

        // An explicit category is a new search scope. Carry the old price
        // only if the shopper explicitly requests the same budget, never the
        // previous product IDs, query words, category or similarity topic.
        if ($sameBudget) {
            if ($context === null || $contextInvalid || ! AiStorefrontBudget::hasBound($context['budget'])) {
                return $this->refuse('Bạn muốn giữ khoảng giá nào? Vui lòng cho biết mức giá cần tìm.');
            }
            $filter = $context['budget'];
        }

        if ($categoryId !== null && $this->categories->isBrowseResidual($category['residual'])) {
            return $this->searchAnswer('', $filter, $categoryId, $assumed, true);
        }

        if (! $this->client->configured()) {
            throw new AiUnavailableException;
        }

        $intent = $this->classifier->classifyStorefront($shoppingMessage, $this->categories->modelChoices($catalog));

        if ($intent['topic'] === 'product_search') {
            // The parsed user text, not the model, supplies bounds and category.
            // Without explicit comparison syntax, an inclusive max is allowed
            // only when the customer actually stated exactly that amount.
            if ($parsed === null && ! $sameBudget) {
                if ($intent['min_price'] !== null
                    || ($intent['max_price'] !== null && ! $this->budgets->matchesModelAmount($shoppingMessage, $intent['max_price']))) {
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
            'product_similar' => $this->similarAnswer($intent['product_refs'], $filter),
            'ambiguous' => $this->refuse(AiGuard::REFUSAL_AMBIGUOUS),
            default => $this->refuse(AiGuard::REFUSAL_STOREFRONT),
        };
    }

    private function invalidBudget(): array
    {
        return $this->refuse('Vui lòng nhập mức giá VND hợp lệ, ví dụ trên 200k, dưới 350k hoặc từ 500k đến 1 triệu (giá nhỏ nhất không lớn hơn giá lớn nhất).');
    }

    /** Price-only follow-ups keep the last product/category search, not its card list. */
    private function isContextualBudget(string $query): bool
    {
        $text = trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($query))), " \t\n\r.,;!?");

        return preg_match('/^(?:(?:vay|vay thi|the con|con|doi sang|tim lai|tim|xem|goi y|gia|muc gia|co loai|co cai|co mau|co san pham)\s*)?(?:(?:thi sao|co khong|thoi|khong|nua|di|nhe|a))?$/D', $text) === 1;
    }

    /** Preserve a compatible opposite bound during a contextual refinement. */
    private function refinePrice(array $filter, array $previous): array
    {
        if (! AiStorefrontBudget::hasBound($filter)) {
            return $filter; // explicit clear: both nullable bounds become unbounded
        }

        $requested = $filter;
        if ($filter['min_price'] === null) {
            $filter['min_price'] = $previous['min_price'];
            $filter['min_exclusive'] = $previous['min_exclusive'];
        } elseif ($filter['max_price'] === null) {
            $filter['max_price'] = $previous['max_price'];
            $filter['max_exclusive'] = $previous['max_exclusive'];
        }

        // An incompatible old opposite bound must never block a new explicit request.
        return AiStorefrontBudget::validFilter($filter) ? $filter : $requested;
    }

    /** Re-load each ordered ID from this tenant's active catalog; never shift positions after a deletion. */
    private function contextProducts(array $context): ?array
    {
        $ids = $context['ids'];
        $categoryId = $context['category_id'];
        if ($categoryId !== null && $this->categoryNames($categoryId) === null) {
            return null;
        }
        $builder = Product::query()->where('is_active', true)->whereIn('id', $ids);
        $this->applyCategory($builder, $categoryId);
        $loaded = $this->withDisplayPrice($builder)->with(['thumbnail.media', 'images.media', 'category'])->get()->keyBy('id');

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
        if ($context === null || ($products = $this->contextProducts($context)) === null || $products === []) {
            return $followup['action'] === 'compare' ? $this->compareAnswer([]) : $this->missingContext();
        }

        if ($followup['action'] === 'cheaper') {
            // Compare against the cheapest current result, not a stale
            // browser price. Currency input stays in whole dong.
            $lowest = min(array_map(fn (Product $product): float => $this->displayPrice($product), $products));
            $amount = (int) floor($lowest);
            $prior = $context['budget'];
            $budget = AiStorefrontBudget::filter(null, $amount, false, $lowest === (float) $amount);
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
                    'answer' => 'Tôi chưa tìm thấy khoảng giá thấp hơn.',
                    'products' => [],
                    'topic' => 'product_search',
                ];
            }

            return $this->searchAnswer($query, $budget, $categoryId, null, true);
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
                'answer' => $this->label($selected[0]->name, (int) $selected[0]->id).' có giá thấp nhất '.$this->price($this->displayPrice($selected[0])).'.',
                'products' => [$this->card($selected[0])],
                'topic' => 'product_selection',
            ],
        };

        return $this->remember($result, $context['query'], $context['budget'], $context['category_id']);
    }

    private function remember(array $result, string $query, array $budget, int|array|null $categoryId = null): array
    {
        if (($result['kind'] === 'answer' && $result['products'] !== []) || ($result['kind'] === 'empty' && $result['topic'] === 'product_search')) {
            $result['_context'] = ['query' => $query, 'budget' => $budget, 'category_id' => $categoryId];
        }

        return $result;
    }

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function searchAnswer(string $query, array $budget, int|array|null $categoryId = null, ?int $assumed = null, bool $explicitBrowse = false): array
    {
        if (! $explicitBrowse && $query === '' && ! AiStorefrontBudget::hasBound($budget) && $categoryId === null) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }
        if (! AiStorefrontBudget::validFilter($budget)) {
            return $this->invalidBudget();
        }
        $category = $categoryId === null ? null : $this->categoryNames($categoryId);
        if ($categoryId !== null && $category === null) {
            return $this->refuse('Danh mục này không còn sản phẩm đang bán. Vui lòng chọn danh mục khác.');
        }

        $products = $this->findMatchingProducts($query, $budget, $categoryId);
        // The user's explicit category and validated budget are hard constraints.
        // A descriptive model-generated query can over-specify a use case that
        // the catalog does not index. Offer category matches, never claim exact
        // suitability, and do not widen across categories or prices.
        $categoryAlternatives = false;
        if ($products === [] && $categoryId !== null && $query !== '') {
            $products = $this->findMatchingProducts('', $budget, $categoryId);
            $categoryAlternatives = $products !== [];
        }
        $parts = [];
        if ($category !== null) {
            $parts[] = 'danh mục '.implode(', ', $category);
        }
        if ($budget['min_price'] !== null) {
            $parts[] = 'giá thấp nhất '.($budget['min_exclusive'] ? 'trên ' : 'từ ').$this->price((float) $budget['min_price']);
        }
        if ($budget['max_price'] !== null) {
            $parts[] = 'giá thấp nhất '.($budget['max_exclusive'] ? 'dưới ' : 'không quá ').$this->price((float) $budget['max_price']);
        }
        $description = $parts === [] ? '' : "\n\nBộ lọc:\n".AiAnswerText::bullets($parts);
        $assumption = $assumed !== null ? "\n\nTôi hiểu số tiền viết tắt là nghìn đồng (".$this->price((float) $assumed).').' : '';

        if ($products === []) {
            return $this->remember([
                'kind' => 'empty',
                'answer' => 'Tôi chưa tìm thấy sản phẩm phù hợp.'.$description.$assumption,
                'products' => [],
                'topic' => 'product_search',
            ], $query, $budget, $categoryId);
        }

        $cards = array_map(fn (Product $product): array => $this->card($product), $products);
        $items = array_map(fn (array $card): string => $card['name'].' ('.$this->price($card['price']).')', $cards);

        return $this->remember([
            'kind' => 'answer',
            'answer' => ($categoryAlternatives ? 'Chưa tìm thấy sản phẩm khớp chính xác nhu cầu. Dưới đây là '.count($cards).' lựa chọn cùng danh mục để bạn tham khảo (chưa xác nhận phù hợp mục đích sử dụng).' : 'Tôi tìm thấy '.count($cards).' sản phẩm phù hợp.').$description.$assumption."\n\nSản phẩm:\n".AiAnswerText::numbered($items)."\n\nGiá là mức thấp nhất của biến thể đang bán; từng biến thể có thể có giá khác.",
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
            $detail = $label.' — giá thấp nhất '.$this->price($this->displayPrice($product));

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
    private function similarAnswer(array $refs, array $budget): array
    {
        if ($refs === []) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }

        $source = $this->resolveProduct($refs[0]);

        if (! $source instanceof Product) {
            return $this->refuse('Xin lỗi, tôi không tìm thấy sản phẩm để gợi ý tương tự trong cửa hàng.');
        }

        return $this->remember($this->similarFrom($source, $budget), '', $budget);
    }

    private function similarFrom(Product $source, array $budget, int|array|null $categoryId = null): array
    {
        $ids = array_values(array_filter(array_unique(array_map(
            fn (array $row): int => (int) ($row['id'] ?? 0),
            $this->related->related($source, 4, array_merge($budget, ['display_price' => true], $categoryId === null ? [] : ['category_id' => $categoryId])),
        )), fn (int $id): bool => $id > 0 && $id !== (int) $source->id));

        $builder = Product::query()->where('is_active', true)->whereIn('id', $ids);
        $this->applyBudget($builder, $budget);
        $this->applyCategory($builder, $categoryId);
        $active = $this->withDisplayPrice($builder)->with(['thumbnail.media', 'images.media'])->get()->keyBy('id');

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
            'answer' => 'Một số sản phẩm tương tự '.$this->label($source->name, (int) $source->id).":\n\n".AiAnswerText::numbered($items)."\n\nGiá là mức thấp nhất của biến thể đang bán; từng biến thể có thể có giá khác.",
            'products' => $cards,
            'topic' => 'product_similar',
        ];
    }

    /**
     * @return array<int, Product>
     */
    private function findMatchingProducts(string $query, array $budget, int|array|null $categoryId): array
    {
        $relations = ['thumbnail.media', 'images.media'];

        if ($query === '') {
            $builder = Product::query()->where('is_active', true);
            $this->applyBudget($builder, $budget);
            $this->applyCategory($builder, $categoryId);

            return $this->withDisplayPrice($builder)->with($relations)
                ->orderBy('ai_display_price')
                ->orderBy('id')
                ->limit(self::CARD_LIMIT)
                ->get()
                ->all();
        }

        // Filter the complete ranked candidate list before taking 8 cards;
        // expensive products at the front must not hide affordable matches.
        $result = $this->search->rank($query, array_merge($budget, ['display_price' => true], $categoryId === null ? [] : ['category_id' => $categoryId]));
        $ids = array_values(array_unique(array_map('intval', $result['ids'] ?? [])));
        $ordered = [];

        foreach (array_chunk($ids, 250) as $chunk) {
            $builder = Product::query()
                ->where('is_active', true)
                ->whereIn('id', $chunk);
            $this->applyBudget($builder, $budget);
            $this->applyCategory($builder, $categoryId);
            $loaded = $this->withDisplayPrice($builder)->with($relations)->get()->keyBy('id');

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
        $price = ProductPriceFilter::priceExpression(displayPrice: true, qualified: false);
        if ($budget['min_price'] !== null) {
            $builder->whereRaw($price.($budget['min_exclusive'] ? ' > ?' : ' >= ?'), [$budget['min_price']]);
        }
        if ($budget['max_price'] !== null) {
            $builder->whereRaw($price.($budget['max_exclusive'] ? ' < ?' : ' <= ?'), [$budget['max_price']]);
        }
    }

    /** @param Builder<Product> $builder
     * @return Builder<Product>
     */
    private function withDisplayPrice(Builder $builder): Builder
    {
        return $builder->select('products.*')
            ->selectRaw(ProductPriceFilter::priceExpression(displayPrice: true, qualified: false).' AS ai_display_price');
    }

    private function displayPrice(Product $product): float
    {
        return (float) ($product->getAttribute('ai_display_price') ?? $product->base_price);
    }

    /** @param int|array<int,int> $scope
     * @return array<int,string>|null
     */
    private function categoryNames(int|array $scope): ?array
    {
        $names = [];
        foreach ((array) $scope as $root) {
            $category = $this->categories->fresh($root);
            if ($category === null) {
                return null;
            }
            $names[] = $this->guard->sanitizeUntrusted($category->name);
        }

        return $names;
    }

    /** @param Builder<Product> $builder */
    private function applyCategory(Builder $builder, int|array|null $categoryId): void
    {
        if ($categoryId !== null) {
            $roots = (array) $categoryId;
            $builder->whereRaw(CategoryHierarchy::productPredicate(rootCount: count($roots)), $roots);
        }
    }

    private function resolveProduct(string $ref): ?Product
    {
        $ref = trim($ref);

        if ($ref === '') {
            return null;
        }

        $base = fn (): Builder => $this->withDisplayPrice(Product::query())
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
            'price' => round($this->displayPrice($product), 2),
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
