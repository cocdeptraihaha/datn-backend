<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantCartController extends Controller
{
    private function getOrCreateCart(Request $request): Cart
    {
        $sessionId = $request->header('X-Cart-Session') ?? $request->input('session_id');

        if (! $sessionId) {
            $sessionId = (string) \Illuminate\Support\Str::uuid();
        }

        $cart = Cart::firstOrCreate(['session_id' => $sessionId]);
        $cart->load(['items.variant.product.thumbnail.media', 'items.variant.attributeValues.attribute']);

        return $cart;
    }

    public function show(Request $request): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);

        return response()->json([
            'session_id' => $cart->session_id,
            'cart' => $cart,
        ]);
    }

    public function addItem(Request $request): JsonResponse
    {
        $request->validate([
            'variant_id' => 'required|exists:product_variants,id',
            'quantity' => 'required|integer|min:1',
        ]);

        $variant = ProductVariant::findOrFail($request->input('variant_id'));
        if ($variant->stock_quantity < $request->input('quantity')) {
            return response()->json([
                'message' => 'Số lượng tồn kho không đủ (còn ' . $variant->stock_quantity . ' sản phẩm)',
            ], 422);
        }

        $cart = $this->getOrCreateCart($request);

        $item = CartItem::firstOrNew([
            'cart_id' => $cart->id,
            'variant_id' => $variant->id,
        ]);

        $newQty = ($item->exists ? $item->quantity : 0) + $request->input('quantity');

        if ($variant->stock_quantity < $newQty) {
            return response()->json([
                'message' => 'Tổng số lượng vượt quá tồn kho (còn ' . $variant->stock_quantity . ' sản phẩm)',
            ], 422);
        }

        $item->quantity = $newQty;
        $item->save();

        $cart->load(['items.variant.product.thumbnail.media', 'items.variant.attributeValues.attribute']);

        return response()->json([
            'message' => 'Đã thêm sản phẩm vào giỏ hàng',
            'session_id' => $cart->session_id,
            'cart' => $cart,
        ]);
    }

    public function updateItem(Request $request, int $itemId): JsonResponse
    {
        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        $cart = $this->getOrCreateCart($request);
        $item = CartItem::where('cart_id', $cart->id)->where('id', $itemId)->firstOrFail();

        $variant = $item->variant;
        if ($variant->stock_quantity < $request->input('quantity')) {
            return response()->json([
                'message' => 'Số lượng tồn kho không đủ (còn ' . $variant->stock_quantity . ' sản phẩm)',
            ], 422);
        }

        $item->quantity = $request->input('quantity');
        $item->save();

        $cart->load(['items.variant.product.thumbnail.media', 'items.variant.attributeValues.attribute']);

        return response()->json([
            'message' => 'Cập nhật giỏ hàng thành công',
            'session_id' => $cart->session_id,
            'cart' => $cart,
        ]);
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        $cart = $this->getOrCreateCart($request);
        CartItem::where('cart_id', $cart->id)->where('id', $itemId)->delete();

        $cart->load(['items.variant.product.thumbnail.media', 'items.variant.attributeValues.attribute']);

        return response()->json([
            'message' => 'Đã xóa sản phẩm khỏi giỏ',
            'session_id' => $cart->session_id,
            'cart' => $cart,
        ]);
    }
}
