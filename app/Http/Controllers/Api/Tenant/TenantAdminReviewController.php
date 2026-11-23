<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TenantAdminReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Review::with(['product:id,name', 'customer:id,first_name,last_name', 'images.media'])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(
            $query->paginate($request->input('per_page', 20))
        );
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'status' => 'required|in:pending,approved,rejected',
        ]);

        $review = Review::findOrFail($id);
        $review->update(['status' => $request->status]);

        // Clear product cache
        Cache::forget('tenant_'.tenant('id').'_product_'.$review->product_id);

        return response()->json([
            'message' => 'Review status updated successfully',
            'review' => $review,
        ]);
    }
}
