<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\RelatedProductService;
use App\Services\Catalog\StorefrontProductPresenter;
use App\Services\Search\ProductSearchService;
use App\Services\Search\SearchQueryNormalizer;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;

class ProductController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly StorefrontProductPresenter $cards,
        private readonly ProductSearchService $search,
        private readonly RelatedProductService $relatedProducts,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('throttle:product-search', only: ['index']),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        if ($request->filled('search')) {
            return $this->searchIndex($request);
        }

        $cacheKey = StorefrontCache::indexKey(md5(json_encode($request->all())));

        $products = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($request) {
            $query = Product::query()
                ->where('is_active', true)
                ->with($this->cards->relations());

            if ($request->filled('category_id')) {
                $query->where('category_id', $request->input('category_id'));
            }

            if ($request->filled('category_slug')) {
                $category = Category::where('slug', $request->input('category_slug'))->first();
                if ($category) {
                    if ($this->aggregatesFashionDemoChildren()) {
                        $categoryIds = Category::query()
                            ->where('parent_id', $category->id)
                            ->pluck('id')
                            ->push($category->id)
                            ->all();

                        $query->whereIn('category_id', $categoryIds);
                    } else {
                        $query->where('category_id', $category->id);
                    }
                }
            }

            $sort = $request->input('sort', 'latest');
            if ($sort === 'price_asc') {
                $query->orderBy('base_price', 'asc');
            } elseif ($sort === 'price_desc') {
                $query->orderBy('base_price', 'desc');
            } else {
                $query->latest();
            }

            return $query->paginate($request->input('per_page', 12))
                ->through(fn (Product $product) => $this->cards->normalize($product, withAvailability: false))
                ->toArray();
        });

        foreach ($products['data'] as $index => $product) {
            $products['data'][$index] = $this->cards->withAvailability($product);
        }

        return ApiResponse::paginatedArray($products, [
            'tenant' => tenant('id'),
            'tenant_id' => tenant('id'),
        ]);
    }

    private function aggregatesFashionDemoChildren(): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            return false;
        }

        $profile = tenant('fashion_profile');
        $demo = tenant('demo');

        return in_array($demo, [true, 1, '1'], true)
            && is_string($profile)
            && in_array($profile, ['nep-studio', 'nhip-daily'], true);
    }

    private function searchIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['required', 'string', 'max:'.SearchQueryNormalizer::MAX_QUERY_LENGTH],
            'category_id' => ['nullable', 'integer'],
            'category_slug' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', 'max:32'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.ProductSearchService::MAX_PAGE],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.ProductSearchService::MAX_PER_PAGE],
        ]);

        $query = $validated['search'];
        $filters = [];

        if (isset($validated['category_id'])) {
            $filters['category_id'] = (int) $validated['category_id'];
        }

        $slug = isset($validated['category_slug']) ? trim($validated['category_slug']) : '';

        if ($slug !== '') {
            $filters['category_slug'] = $slug;
        }

        $sortInput = $validated['sort'] ?? null;
        $sort = is_string($sortInput) ? strtolower(trim($sortInput)) : 'relevance';

        if (! in_array($sort, ['relevance', 'price_asc', 'price_desc', 'latest'], true)) {
            $sort = 'relevance';
        }

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 12);

        $semanticEnabled = (bool) config('semantic-search.enabled', false);
        $model = (string) config('semantic-search.model', 'embeddinggemma-300m-q4');
        $fingerprint = md5((string) json_encode([
            'search' => trim($query),
            'filters' => $filters,
            'sort' => $sort,
            'page' => $page,
            'per_page' => $perPage,
            'semantic' => $semanticEnabled ? 1 : 0,
        ], JSON_INVALID_UTF8_SUBSTITUTE));
        $cacheKey = StorefrontCache::searchKey($fingerprint, $model);

        $products = Cache::get($cacheKey);

        if (! is_array($products)) {
            $result = $this->search->search($query, $filters, $sort, $page, $perPage, $semanticEnabled);
            $ids = $result['ids'];

            $loaded = $ids === []
                ? collect()
                : Product::query()
                    ->where('is_active', true)
                    ->whereIn('id', $ids)
                    ->with($this->cards->relations())
                    ->get()
                    ->keyBy('id');

            $ordered = [];

            foreach ($ids as $id) {
                $product = $loaded->get($id);

                if ($product instanceof Product) {
                    $ordered[] = $this->cards->normalize($product, withAvailability: false);
                }
            }

            $paginator = new LengthAwarePaginator(
                $ordered,
                $result['total'],
                $result['per_page'],
                $result['current_page'],
                ['path' => $request->url(), 'query' => $request->query()],
            );

            $products = $paginator->toArray();
            $cacheTtl = (int) config('semantic-search.cache_ttl', 300);

            if ($result['cacheable'] && $cacheTtl > 0) {
                Cache::put($cacheKey, $products, now()->addSeconds($cacheTtl));
            }
        }

        foreach ($products['data'] as $index => $product) {
            $products['data'][$index] = $this->cards->withAvailability($product);
        }

        return ApiResponse::paginatedArray($products, [
            'tenant' => tenant('id'),
            'tenant_id' => tenant('id'),
        ]);
    }

    public function show(string $identifier): JsonResponse
    {
        $cacheKey = StorefrontCache::productKey($identifier);

        $product = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($identifier) {
            return $this->cards->normalize(
                Product::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($identifier) {
                        if (is_numeric($identifier)) {
                            $q->where('id', (int) $identifier);
                        } else {
                            $q->where('slug', $identifier);
                        }
                    })
                    ->with($this->cards->relations())
                    ->firstOrFail()
            );
        });

        $product = $this->cards->withAvailability($product);

        return ApiResponse::entity($product, null, ['tenant' => tenant('id')]);
    }

    public function related(Request $request, string $identifier): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1'],
        ]);

        $product = Product::query()
            ->where('is_active', true)
            ->where(function ($q) use ($identifier) {
                if (is_numeric($identifier)) {
                    $q->where('id', (int) $identifier);
                } else {
                    $q->where('slug', $identifier);
                }
            })
            ->firstOrFail();

        $limit = (int) ($validated['limit'] ?? RelatedProductService::DEFAULT_LIMIT);

        return ApiResponse::collection(
            $this->relatedProducts->related($product, $limit),
            ['tenant' => tenant('id'), 'tenant_id' => tenant('id')],
        );
    }
}
