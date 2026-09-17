<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TenantMediaController extends Controller
{
    public function index(): JsonResponse
    {
        $media = Media::latest()->paginate(20);
        return response()->json($media);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,jpg,png,webp,mp4,svg|max:10240',
            'alt_text' => 'nullable|string|max:255',
        ]);

        $file = $request->file('file');
        $path = $file->store('media', 'public');
        $url = Storage::disk('public')->url($path);

        $media = Media::create([
            'disk' => 'public',
            'path' => $path,
            'url' => $url,
            'mime_type' => $file->getClientMimeType() ?: 'application/octet-stream',
            'size_bytes' => $file->getSize(),
            'alt_text' => $validated['alt_text'] ?? null,
        ]);

        return response()->json([
            'message' => 'Tải lên media thành công',
            'media' => $media,
        ], 201);
    }

    public function assignToProduct(Request $request, int $productId): JsonResponse
    {
        $validated = $request->validate([
            'media_id' => 'required|exists:media,id',
            'variant_id' => 'nullable|exists:product_variants,id',
            'is_thumbnail' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ]);

        $product = Product::findOrFail($productId);

        if (!empty($validated['is_thumbnail'])) {
            ProductImage::where('product_id', $productId)->update(['is_thumbnail' => false]);
        }

        $image = ProductImage::create([
            'product_id' => $product->id,
            'variant_id' => $validated['variant_id'] ?? null,
            'media_id' => $validated['media_id'],
            'is_thumbnail' => $validated['is_thumbnail'] ?? false,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        return response()->json([
            'message' => 'Gán ảnh cho sản phẩm thành công',
            'product_image' => $image->load('media'),
        ], 201);
    }
}
