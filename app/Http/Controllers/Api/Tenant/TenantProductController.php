<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Http\Responses\ApiResponse;
use App\Models\Category;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\Search\ProductSearchService;
use App\Services\Search\SearchQueryNormalizer;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;

class TenantProductController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly ProductSearchService $search,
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
                ->with([
                    'category',
                    'images.media',
                    'thumbnail.media',
                    'variants' => function ($q) {
                        $q->where('is_active', true)->with('attributeValues.attribute');
                    },
                ]);

            if ($request->filled('category_id')) {
                $query->where('category_id', $request->input('category_id'));
            }

            if ($request->filled('category_slug')) {
                $category = Category::where('slug', $request->input('category_slug'))->first();
                if ($category) {
                    $query->where('category_id', $category->id);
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

            // Cache only pure JSON-compatible arrays. The configured cache
            // store refuses to unserialize PHP objects
            // (config('cache.serializable_classes') is a 3-class allowlist
            // that does not include Product/Resource), and a top-level
            // resolve() still leaves nested resources and timestamps as
            // objects. normalizeProduct() JSON round-trips the resource so
            // cold and warm responses are identical.
            return $query->paginate($request->input('per_page', 12))
                ->through(fn (Product $product) => $this->normalizeProduct($product, withAvailability: false))
                ->toArray();
        });

        // Availability changes on every order, so it is never cached with the
        // catalog; it is overlaid on each response from the authoritative levels.
        foreach ($products['data'] as $index => $product) {
            $products['data'][$index] = $this->withAvailability($product);
        }

        return ApiResponse::paginatedArray($products, [
            'tenant' => tenant('id'),
            'tenant_id' => tenant('id'),
        ]);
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
                    ->with([
                        'category',
                        'images.media',
                        'thumbnail.media',
                        'variants' => function ($q) {
                            $q->where('is_active', true)->with('attributeValues.attribute');
                        },
                    ])
                    ->get()
                    ->keyBy('id');

            $ordered = [];

            foreach ($ids as $id) {
                $product = $loaded->get($id);

                if ($product instanceof Product) {
                    $ordered[] = $this->normalizeProduct($product, withAvailability: false);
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
            $products['data'][$index] = $this->withAvailability($product);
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
            return $this->normalizeProduct(
                Product::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($identifier) {
                        if (is_numeric($identifier)) {
                            $q->where('id', (int) $identifier);
                        } else {
                            $q->where('slug', $identifier);
                        }
                    })
                    ->with([
                        'category',
                        'images.media',
                        'thumbnail.media',
                        'variants' => function ($q) {
                            $q->where('is_active', true)->with('attributeValues.attribute');
                        },
                    ])
                    ->firstOrFail()
            );
        });

        $product = $this->withAvailability($product);

        return ApiResponse::entity($product, null, ['tenant' => tenant('id')]);
    }

    /**
     * Convert a product resource into a plain array with no objects left at
     * any depth, so it can be safely serialized by the cache store.
     */
    private function normalizeProduct(Product $product, bool $withAvailability = true): array
    {
        $payload = json_decode(
            json_encode(ProductResource::make($product)->resolve(), JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return $withAvailability ? $this->withAvailability($payload) : $payload;
    }

    /**
     * Overlay the authoritative available quantity onto a product payload.
     *
     * Storefront availability must be the same number the cart and merchant
     * enforce (active inventory levels), not a second source of truth.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withAvailability(array $payload): array
    {
        $variantIds = array_map(fn (array $variant): int => (int) $variant['id'], $payload['variants'] ?? []);

        if ($variantIds === []) {
            return $payload;
        }

        $available = $this->inventory->availableForMany($variantIds);

        foreach ($payload['variants'] as $index => $variant) {
            $payload['variants'][$index]['stock_quantity'] = $available[$variant['id']] ?? 0;
            $payload['variants'][$index]['available'] = $available[$variant['id']] ?? 0;
        }

        return $payload;
    }
}
