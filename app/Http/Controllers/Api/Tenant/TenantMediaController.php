<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ReviewImage;
use App\Models\SitePage;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantMediaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Media::query();

        if ($request->filled('search')) {
            $search = '%'.mb_strtolower($request->string('search')->toString()).'%';
            $query->where(function ($q) use ($search) {
                $q->whereRaw('lower(alt_text) like ?', [$search])
                    ->orWhereRaw('lower(path) like ?', [$search]);
            });
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        return response()->json($query->latest()->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,jpg,png,webp,mp4,svg|max:10240',
            'alt_text' => 'nullable|string|max:255',
        ]);

        // Fall back to the local disk when R2 is not configured (tests/local dev).
        $disk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';
        $file = $request->file('file');
        $path = $file->storePubliclyAs(
            'tenants/'.(tenant('id') ?? 'central').'/media/'.now()->format('Y/m'),
            Str::uuid().'.'.($file->guessExtension() ?: 'bin'),
            ['disk' => $disk],
        );

        if ($path === false) {
            return response()->json(['message' => 'Không lưu được tệp tin.'], 500);
        }

        $media = Media::create([
            'disk' => $disk,
            'path' => $path,
            'url' => Storage::disk($disk)->url($path),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $file->getSize(),
            'alt_text' => $validated['alt_text'] ?? null,
        ]);

        return response()->json([
            'message' => 'Tải lên media thành công',
            'media' => $media,
        ], 201);
    }

    public function update(Request $request, Media $media): JsonResponse
    {
        $validated = $request->validate([
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $media->update($validated);

        return response()->json([
            'message' => 'Cập nhật media thành công',
            'media' => $media,
        ]);
    }

    public function destroy(Media $media): JsonResponse
    {
        if ($media->productImages()->exists()) {
            return response()->json(['message' => 'Ảnh đang được dùng cho sản phẩm, không thể xóa.'], 422);
        }

        $usedInPages = SitePage::query()
            ->get(['draft_data', 'published_data'])
            ->contains(fn (SitePage $page) => $this->payloadHasMediaId($page->draft_data, $media->id)
                || $this->payloadHasMediaId($page->published_data, $media->id));

        if ($usedInPages) {
            return response()->json(['message' => 'Ảnh đang được dùng trên trang nội dung, không thể xóa.'], 422);
        }

        if (ReviewImage::query()->where('media_id', $media->id)->exists()) {
            return response()->json(['message' => 'Ảnh đang được dùng trong đánh giá, không thể xóa.'], 422);
        }

        $usedInReturns = OrderReturn::query()
            ->whereNotNull('image_media_ids')
            ->get()
            ->contains(fn (OrderReturn $return) => in_array($media->id, $return->image_media_ids ?? [], true));

        if ($usedInReturns) {
            return response()->json(['message' => 'Ảnh đang được dùng trong đổi trả, không thể xóa.'], 422);
        }

        Storage::disk($media->disk)->delete($media->path);
        $media->delete();

        return response()->json(['message' => 'Đã xóa media']);
    }

    private function payloadHasMediaId(mixed $payload, int $mediaId): bool
    {
        if (! is_array($payload)) {
            return false;
        }

        foreach ($payload as $key => $value) {
            if ($key === 'mediaId' && (int) $value === $mediaId) {
                return true;
            }

            if ($this->payloadHasMediaId($value, $mediaId)) {
                return true;
            }
        }

        return false;
    }

    public function assignToProduct(Request $request, int $productId): JsonResponse
    {
        $validated = $request->validate([
            'media_id' => 'required|exists:media,id',
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where('product_id', $productId),
            ],
            'is_thumbnail' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ]);

        $product = Product::findOrFail($productId);

        if (! empty($validated['is_thumbnail'])) {
            ProductImage::where('product_id', $productId)->update(['is_thumbnail' => false]);
        }

        $image = ProductImage::create([
            'product_id' => $product->id,
            'variant_id' => $validated['variant_id'] ?? null,
            'media_id' => $validated['media_id'],
            'is_thumbnail' => $validated['is_thumbnail'] ?? false,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Gán ảnh cho sản phẩm thành công',
            'product_image' => $image->load('media'),
        ], 201);
    }

    public function updateProductImage(Request $request, int $productId, int $imageId): JsonResponse
    {
        $validated = $request->validate([
            'is_thumbnail' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $image = ProductImage::where('product_id', $productId)->findOrFail($imageId);

        DB::transaction(function () use ($image, $validated) {
            if (! empty($validated['is_thumbnail'])) {
                ProductImage::where('product_id', $image->product_id)->update(['is_thumbnail' => false]);
            }

            $image->update($validated);
        });

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Cập nhật ảnh sản phẩm thành công',
            'product_image' => $image->fresh('media'),
        ]);
    }

    public function destroyProductImage(int $productId, int $imageId): JsonResponse
    {
        $image = ProductImage::where('product_id', $productId)->findOrFail($imageId);
        $wasThumbnail = $image->is_thumbnail;
        $image->delete();

        if ($wasThumbnail) {
            ProductImage::where('product_id', $productId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first()
                ?->update(['is_thumbnail' => true]);
        }

        StorefrontCache::invalidate();

        return response()->json(['message' => 'Đã xóa ảnh sản phẩm']);
    }
}
