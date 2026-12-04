<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AddCartItemRequest;
use App\Http\Requests\Tenant\UpdateCartItemRequest;
use App\Http\Resources\CartResource;
use App\Http\Responses\ApiResponse;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TenantCartController extends Controller
{
    private const CART_RELATIONS = [
        'items.variant.product.thumbnail.media',
        'items.variant.attributeValues.attribute',
    ];

    public function __construct(private readonly InventoryService $inventory) {}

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

    public function show(Request $request): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);

        // `session_id` là thông tin vận chuyển phiên, không phải ruột giỏ hàng.
        return ApiResponse::entity(CartResource::make($cart), null, ['session_id' => $cart->session_id]);
    }

    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $variant = ProductVariant::findOrFail($validated['variant_id']);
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
            CartResource::make($cart),
            'Đã thêm sản phẩm vào giỏ hàng',
            ['session_id' => $cart->session_id],
        );
    }

    public function updateItem(UpdateCartItemRequest $request, int $itemId): JsonResponse
    {
        $validated = $request->validated();

        $cart = $this->getOrCreateCart($request);
        $item = CartItem::where('cart_id', $cart->id)->where('id', $itemId)->firstOrFail();

        $variant = $item->variant;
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
            CartResource::make($cart),
            'Cập nhật giỏ hàng thành công',
            ['session_id' => $cart->session_id],
        );
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);
        CartItem::where('cart_id', $cart->id)->where('id', $itemId)->delete();

        $cart->load(self::CART_RELATIONS);

        return ApiResponse::entity(
            CartResource::make($cart),
            'Đã xóa sản phẩm khỏi giỏ',
            ['session_id' => $cart->session_id],
        );
    }
}
