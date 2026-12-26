<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AddCartItemRequest;
use App\Http\Requests\Tenant\UpdateCartItemRequest;
use App\Http\Resources\CartResource;
use App\Http\Responses\ApiResponse;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Services\Checkout\SalesEntitlementService;
use App\Services\Inventory\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CartController extends Controller
{
    private const CART_RELATIONS = [
        'items.variant.product.thumbnail.media',
        'items.variant.attributeValues.attribute',
    ];

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly SalesEntitlementService $sales,
    ) {}

    private function getOrCreateCart(Request $request): Cart
    {
        $sessionId = $request->header('X-Cart-Session') ?? $request->input('session_id');

        if (! $sessionId) {
            $sessionId = (string) Str::uuid();
        }

        $cart = Cart::firstOrCreate(['session_id' => $sessionId]);
        $cart->load(self::CART_RELATIONS);

        return $cart;
    }

    /**
     * The cart uses the same sellable stock as catalog and checkout, not
     * an outdated variant mirror. These model changes are presentation-only.
     */
    private function cartResource(Cart $cart): CartResource
    {
        $variantIds = $cart->items->pluck('variant_id')->map(fn ($id): int => (int) $id)->all();
        $availability = $this->inventory->availableForMany($variantIds);

        foreach ($cart->items as $item) {
            $variant = $item->variant;

            if ($variant !== null) {
                $variant->stock_quantity = $this->isSellable($variant)
                    ? ($availability[$variant->id] ?? 0)
                    : 0;
            }
        }

        return CartResource::make($cart);
    }

    private function isSellable(?ProductVariant $variant): bool
    {
        return $variant !== null && $variant->is_active && $variant->product?->is_active === true;
    }

    public function show(Request $request): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);

        return ApiResponse::entity($this->cartResource($cart), null, ['session_id' => $cart->session_id]);
    }

    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $validated = $request->validated();
        if (! $this->sales->hasActive()) {
            return $this->salesUnavailable();
        }

        $variant = ProductVariant::with('product')->findOrFail($validated['variant_id']);

        if (! $this->isSellable($variant)) {
            return response()->json(['message' => 'Sản phẩm hoặc biến thể không còn kinh doanh.'], 422);
        }

        $available = $this->inventory->availableFor((int) $variant->id);

        if ($available < $validated['quantity']) {
            return response()->json([
                'message' => 'Số lượng tồn kho không đủ (còn '.$available.' sản phẩm)',
            ], 422);
        }

        $cart = $this->getOrCreateCart($request);

        $item = CartItem::firstOrNew([
            'cart_id' => $cart->id,
            'variant_id' => $variant->id,
        ]);

        $newQty = ($item->exists ? $item->quantity : 0) + $validated['quantity'];

        if ($available < $newQty) {
            return response()->json([
                'message' => 'Tổng số lượng vượt quá tồn kho (còn '.$available.' sản phẩm)',
            ], 422);
        }

        $item->quantity = $newQty;
        $item->save();

        $cart->load(self::CART_RELATIONS);

        return ApiResponse::entity(
            $this->cartResource($cart),
            'Đã thêm sản phẩm vào giỏ hàng',
            ['session_id' => $cart->session_id],
        );
    }

    public function updateItem(UpdateCartItemRequest $request, int $itemId): JsonResponse
    {
        $validated = $request->validated();
        $cart = $this->getOrCreateCart($request);

        return DB::transaction(function () use ($validated, $cart, $itemId): JsonResponse {
            $item = CartItem::where('cart_id', $cart->id)->where('id', $itemId)->lockForUpdate()->firstOrFail();

            // Read the current quantity under lock: even simultaneous cart
            // edits must not increase an item while sales are closed.
            if ((int) $validated['quantity'] > (int) $item->quantity && ! $this->sales->hasActive()) {
                return $this->salesUnavailable();
            }

            $item->load('variant.product');
            $variant = $item->variant;

            if ($variant === null || ! $this->isSellable($variant)) {
                return response()->json(['message' => 'Sản phẩm hoặc biến thể không còn kinh doanh.'], 422);
            }

            $available = $this->inventory->availableFor((int) $variant->id);

            if ($available < $validated['quantity']) {
                return response()->json([
                    'message' => 'Số lượng tồn kho không đủ (còn '.$available.' sản phẩm)',
                ], 422);
            }

            $item->quantity = $validated['quantity'];
            $item->save();
            $cart->load(self::CART_RELATIONS);

            return ApiResponse::entity(
                $this->cartResource($cart),
                'Cập nhật giỏ hàng thành công',
                ['session_id' => $cart->session_id],
            );
        });
    }

    private function salesUnavailable(): JsonResponse
    {
        return response()->json([
            'message' => SalesEntitlementService::MESSAGE,
            'code' => SalesEntitlementService::CODE,
        ], SalesEntitlementService::STATUS);
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);
        CartItem::where('cart_id', $cart->id)->where('id', $itemId)->delete();

        $cart->load(self::CART_RELATIONS);

        return ApiResponse::entity(
            $this->cartResource($cart),
            'Đã xóa sản phẩm khỏi giỏ',
            ['session_id' => $cart->session_id],
        );
    }
}
