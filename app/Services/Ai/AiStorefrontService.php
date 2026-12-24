<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use App\Models\Product;
use App\Services\Catalog\RelatedProductService;
use App\Services\Search\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;

class AiStorefrontService
{
    private const CARD_LIMIT = 8;

    public function __construct(
        private readonly AiGuard $guard,
        private readonly GeminiClient $client,
        private readonly AiIntentClassifier $classifier,
        private readonly ProductSearchService $search,
        private readonly RelatedProductService $related,
    ) {}

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    public function chat(string $message): array
    {
        $refusal = $this->guard->rejectLocally($message, 'storefront');

        if ($refusal !== null) {
            return $this->refuse($refusal);
        }

        $budget = AiShortcutCatalog::storefrontBudget($message);

        if ($budget !== null) {
            // The shortcut wording "dưới" is an exclusive VND bound; the
            // regular classifier search keeps its inclusive max_price behavior.
            return $this->searchAnswer('', $budget - 1);
        }

        if (AiShortcutCatalog::isStorefrontCompare($message)) {
            return $this->compareAnswer([]);
        }

        if (! $this->client->configured()) {
            throw new AiUnavailableException;
        }

        $intent = $this->classifier->classifyStorefront($message);

        return match ($intent['topic']) {
            'product_search' => $this->searchAnswer($intent['query'], $intent['max_price']),
            'product_compare' => $this->compareAnswer($intent['product_refs']),
            'product_similar' => $this->similarAnswer($intent['product_refs']),
            'ambiguous' => $this->refuse(AiGuard::REFUSAL_AMBIGUOUS),
            default => $this->refuse(AiGuard::REFUSAL_STOREFRONT),
        };
    }

    /**
     * @return array{kind: string, answer: string, products: array<int, array<string, mixed>>, topic: string|null}
     */
    private function searchAnswer(string $query, int $maxPrice): array
    {
        if ($query === '' && $maxPrice === 0) {
            return $this->refuse(AiGuard::REFUSAL_AMBIGUOUS);
        }

        $products = $this->findMatchingProducts($query, $maxPrice);

        if ($products === []) {
            return [
                'kind' => 'empty',
                'answer' => 'Tôi chưa tìm thấy sản phẩm phù hợp trong cửa hàng.',
                'products' => [],
                'topic' => 'product_search',
            ];
        }

        $cards = array_map(fn (Product $product): array => $this->card($product), $products);
        $items = array_map(
            fn (array $card): string => $card['name'].' ('.$this->price($card['price']).')',
            $cards,
        );

        return [
            'kind' => 'answer',
            'answer' => 'Tôi tìm thấy '.count($cards).' sản phẩm phù hợp: '.implode('; ', $items).'.',
            'products' => $cards,
            'topic' => 'product_search',
        ];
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
            'answer' => 'So sánh sản phẩm: '.implode('; ', $parts).'.',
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

        $cards = [];

        foreach ($this->related->related($source, 4) as $row) {
            $id = (int) ($row['id'] ?? 0);

            if ($id <= 0 || $id === (int) $source->id) {
                continue;
            }

            $imageUrl = $row['thumbnail']['media']['url'] ?? $row['images'][0]['media']['url'] ?? null;

            $cards[] = [
                'id' => $id,
                'slug' => (string) ($row['slug'] ?? ''),
                'name' => $this->label((string) ($row['name'] ?? ''), $id),
                'price' => round((float) ($row['base_price'] ?? 0), 2),
                'image_url' => is_string($imageUrl) && $imageUrl !== '' ? $imageUrl : null,
            ];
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
            'answer' => 'Một số sản phẩm tương tự '.$this->label($source->name, (int) $source->id).': '.implode('; ', $items).'.',
            'products' => $cards,
            'topic' => 'product_similar',
        ];
    }

    /**
     * @return array<int, Product>
     */
    private function findMatchingProducts(string $query, int $maxPrice): array
    {
        $relations = ['thumbnail.media', 'images.media'];

        if ($query === '') {
            $builder = Product::query()->where('is_active', true);
            $this->applyBudget($builder, $maxPrice);

            return $builder->with($relations)
                ->orderBy('base_price')
                ->orderBy('id')
                ->limit(self::CARD_LIMIT)
                ->get()
                ->all();
        }

        $result = $this->search->search($query, [], 'relevance', 1, 50);
        $ids = array_map('intval', $result['ids'] ?? []);

        if ($ids === []) {
            return [];
        }

        $loaded = Product::query()
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->with($relations)
            ->get()
            ->keyBy('id');

        $ordered = [];

        foreach ($ids as $id) {
            $product = $loaded->get($id);

            if (! $product instanceof Product) {
                continue;
            }

            if ($maxPrice > 0 && (float) $product->base_price > $maxPrice) {
                continue;
            }

            $ordered[] = $product;

            if (count($ordered) >= self::CARD_LIMIT) {
                break;
            }
        }

        return $ordered;
    }

    /**
     * @param  Builder<Product>  $builder
     */
    private function applyBudget(Builder $builder, int $maxPrice): void
    {
        if ($maxPrice > 0) {
            $builder->where('base_price', '<=', $maxPrice);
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
        $imageUrl = $product->thumbnail?->media?->url ?? $product->images->first()?->media?->url ?? null;

        return [
            'id' => (int) $product->id,
            'slug' => (string) $product->slug,
            'name' => $this->label($product->name, (int) $product->id),
            'price' => round((float) $product->base_price, 2),
            'image_url' => is_string($imageUrl) && $imageUrl !== '' ? $imageUrl : null,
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
