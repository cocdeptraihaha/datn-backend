<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Http\Responses\ApiResponse;
use App\Models\Media;
use App\Models\Product;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Platform\QuotaService;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ReviewController extends Controller
{
    public function index(Request $request, string $identifier): JsonResponse
    {
        $product = Product::where('id', $identifier)
            ->orWhere('slug', $identifier)
            ->firstOrFail();

        $reviews = $product->reviews()
            ->where('status', 'approved')
            ->with(['customer:id,name', 'images.media'])
            ->latest()
            ->paginate($request->input('per_page', 10));

        $avgRating = $product->reviews()->where('status', 'approved')->avg('rating') ?? 0;

        return ApiResponse::paginated($reviews, [
            'average_rating' => round((float) $avgRating, 1),
            'total_reviews' => $reviews->total(),
        ]);
    }

    public function store(StoreReviewRequest $request, string $identifier): JsonResponse
    {
        $product = Product::where('id', $identifier)
            ->orWhere('slug', $identifier)
            ->firstOrFail();

        $files = $request->file('images', []);
        $disk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';
        $sizes = [];
        $totalBytes = 0;

        foreach ($files as $index => $file) {
            $size = $file->getSize();
            if (! is_int($size) || $size < 0 || $size > PHP_INT_MAX - $totalBytes) {
                throw ValidationException::withMessages(['images' => ['Không xác minh được dung lượng ảnh.']]);
            }
            $sizes[$index] = $size;
            $totalBytes += $size;
        }

        $save = function () use ($product, $request, $disk, $files, $sizes): Review {
            $paths = [];
            try {
                return DB::transaction(function () use ($product, $request, $disk, $files, $sizes, &$paths): Review {
                    $review = $product->reviews()->create([
                        'customer_id' => $request->user()->id,
                        'rating' => $request->validated('rating'),
                        'comment' => $request->validated('comment'),
                        'status' => 'pending',
                    ]);

                    foreach ($files as $index => $file) {
                        $path = $file->storePubliclyAs(
                            'tenants/'.(tenant('id') ?? 'central').'/reviews/'.now()->format('Y/m'),
                            Str::uuid().'.'.($file->guessExtension() ?: 'bin'),
                            ['disk' => $disk],
                        );

                        if ($path === false) {
                            throw new RuntimeException('Không lưu được ảnh đánh giá.');
                        }
                        $paths[] = $path;

                        $media = Media::create([
                            'disk' => $disk,
                            'path' => $path,
                            'url' => Storage::disk($disk)->url($path),
                            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                            'size_bytes' => $sizes[$index],
                            'alt_text' => null,
                        ]);

                        $review->images()->create([
                            'media_id' => $media->id,
                            'sort_order' => $index,
                        ]);
                    }

                    return $review;
                });
            } catch (Throwable $exception) {
                // Clean up files only when the tenant write failed. A
                // completed tenant commit must never lose its media if the
                // outer central quota transaction subsequently fails.
                foreach ($paths as $path) {
                    try {
                        Storage::disk($disk)->delete($path);
                    } catch (Throwable $cleanup) {
                        report($cleanup);
                    }
                }

                throw $exception;
            }
        };

        if ($files === []) {
            // A text-only review does not consume the media storage quota.
            $review = $save();
        } else {
            $tenant = Tenant::query()->find(tenant('id'));
            if ($tenant === null) {
                throw ValidationException::withMessages(['subscription' => ['Không xác định được gói dịch vụ của cửa hàng.']]);
            }

            // Check the entire image batch before storing anything. Both
            // merchant uploads and reviews share the same tenant lock.
            $review = app(QuotaService::class)->enforceStorageBytes($tenant, $totalBytes, $save);
        }

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ReviewResource::make($review->load('images.media')),
            'Review submitted successfully and is pending approval.',
            [],
            201,
        );
    }
}
