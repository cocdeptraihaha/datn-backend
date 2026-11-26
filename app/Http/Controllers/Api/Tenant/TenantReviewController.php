<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Http\Responses\ApiResponse;
use App\Models\Media;
use App\Models\Product;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TenantReviewController extends Controller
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

        $review = $product->reviews()->create([
            'customer_id' => $request->user()->id,
            'rating' => $request->validated('rating'),
            'comment' => $request->validated('comment'),
            'status' => 'pending', // Requires admin approval
        ]);

        $disk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';

        foreach ($request->file('images', []) as $index => $file) {
            $path = $file->storePubliclyAs(
                'tenants/'.(tenant('id') ?? 'central').'/reviews/'.now()->format('Y/m'),
                Str::uuid().'.'.($file->guessExtension() ?: 'bin'),
                ['disk' => $disk],
            );

            $media = Media::create([
                'disk' => $disk,
                'path' => $path,
                'url' => Storage::disk($disk)->url($path),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size_bytes' => $file->getSize(),
                'alt_text' => null,
            ]);

            $review->images()->create([
                'media_id' => $media->id,
                'sort_order' => $index,
            ]);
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
