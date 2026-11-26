<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateReviewStatusRequest;
use App\Http\Resources\ReviewResource;
use App\Http\Responses\ApiResponse;
use App\Models\Review;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantAdminReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Review::with(['product:id,name', 'customer:id,name', 'images.media'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return ApiResponse::paginated(
            $query->paginate($request->input('per_page', 20))
                ->through(fn (Review $review) => ReviewResource::make($review)->resolve()),
        );
    }

    public function updateStatus(UpdateReviewStatusRequest $request, string $id): JsonResponse
    {
        $review = Review::findOrFail($id);
        $review->update(['status' => $request->validated('status')]);

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ReviewResource::make($review),
            'Review status updated successfully',
        );
    }
}
