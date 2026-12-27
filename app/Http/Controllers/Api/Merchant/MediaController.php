<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AssignProductImageRequest;
use App\Http\Requests\Tenant\StoreMediaRequest;
use App\Http\Requests\Tenant\UpdateMediaRequest;
use App\Http\Requests\Tenant\UpdateProductImageRequest;
use App\Http\Resources\MediaResource;
use App\Http\Resources\ProductImageResource;
use App\Http\Responses\ApiResponse;
use App\Models\Media;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ReviewImage;
use App\Models\SitePage;
use App\Models\Tenant;
use App\Services\Platform\QuotaService;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MediaController extends Controller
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

        return ApiResponse::paginated(
            $query->latest()->paginate($perPage)
                ->through(fn (Media $media) => MediaResource::make($media)->resolve()),
        );
    }

    public function store(StoreMediaRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $file = $request->file('file');
        $sizeBytes = $file->getSize();
        if (! is_int($sizeBytes) || $sizeBytes < 0) {
            throw ValidationException::withMessages(['file' => ['Không xác minh được dung lượng tệp.']]);
        }

        $disk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';
        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            throw ValidationException::withMessages(['subscription' => ['Không xác định được gói dịch vụ của cửa hàng.']]);
        }

        $save = function () use ($file, $validated, $disk, $sizeBytes) {
            $path = $file->storePubliclyAs(
                'tenants/'.(tenant('id') ?? 'central').'/media/'.now()->format('Y/m'),
                Str::uuid().'.'.($file->guessExtension() ?: 'bin'),
                ['disk' => $disk],
            );

            if ($path === false) {
                return null;
            }

            try {
                return Media::create([
                    'disk' => $disk,
                    'path' => $path,
                    'url' => Storage::disk($disk)->url($path),
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $sizeBytes,
                    'alt_text' => $validated['alt_text'] ?? null,
                ]);
            } catch (Throwable $exception) {
                // Remove only this failed request's newly uploaded file.
                try {
                    Storage::disk($disk)->delete($path);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }

                throw $exception;
            }
        };

        $media = app(QuotaService::class)->enforceStorageBytes($tenant, $sizeBytes, $save);

        if ($media === null) {
            return response()->json(['message' => 'Không lưu được tệp tin.'], 500);
        }

        return ApiResponse::entity(MediaResource::make($media), 'Tải lên media thành công', [], 201);
    }

    public function update(UpdateMediaRequest $request, Media $media): JsonResponse
    {
        $media->update($request->validated());

        return ApiResponse::entity(MediaResource::make($media), 'Cập nhật media thành công');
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

        // Serialize with owner branding edits, including edits from another active shop.
        return (new Tenant)->getConnection()->transaction(function () use ($media) {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail(tenant('id'));
            if ($tenant->logo_media_id !== null && (int) $tenant->logo_media_id === (int) $media->id) {
                return response()->json(['message' => 'Đổi hoặc gỡ logo cửa hàng trước khi xóa ảnh này.'], 422);
            }

            Storage::disk($media->disk)->delete($media->path);
            $media->delete();

            return response()->json(['message' => 'Đã xóa media']);
        });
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

    public function assignToProduct(AssignProductImageRequest $request, int $productId): JsonResponse
    {
        $validated = $request->validated();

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

        return ApiResponse::entity(
            ProductImageResource::make($image->load('media')),
            'Gán ảnh cho sản phẩm thành công',
            [],
            201,
        );
    }

    public function updateProductImage(UpdateProductImageRequest $request, int $productId, int $imageId): JsonResponse
    {
        $validated = $request->validated();

        $image = ProductImage::where('product_id', $productId)->findOrFail($imageId);

        DB::transaction(function () use ($image, $validated) {
            if (! empty($validated['is_thumbnail'])) {
                ProductImage::where('product_id', $image->product_id)->update(['is_thumbnail' => false]);
            }

            $image->update($validated);
        });

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ProductImageResource::make($image->fresh('media')),
            'Cập nhật ảnh sản phẩm thành công',
        );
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
