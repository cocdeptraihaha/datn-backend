<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TenantReviewController extends Controller
{
    public function index(Request $request, string $identifier): JsonResponse
    {
        $product = Product::where('id', $identifier)
            ->orWhere('slug', $identifier)
            ->firstOrFail();

        $reviews = $product->reviews()
            ->where('status', 'approved')
            ->with('customer:id,first_name,last_name')
            ->latest()
            ->paginate($request->input('per_page', 10));

        $avgRating = $product->reviews()->where('status', 'approved')->avg('rating') ?? 0;

        return response()->json([
            'reviews' => $reviews,
            'average_rating' => round($avgRating, 1),
            'total_reviews' => $reviews->total(),
        ]);
    }

    public function store(Request $request, string $identifier): JsonResponse
    {
        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ]);

        $product = Product::where('id', $identifier)
            ->orWhere('slug', $identifier)
            ->firstOrFail();

        // Customer ID from auth token
        $customerId = $request->user()->id;

        $review = $product->reviews()->create([
            'customer_id' => $customerId,
            'rating' => $request->rating,
            'comment' => $request->comment,
            'status' => 'pending', // Requires admin approval
        ]);

        // Clear product cache
        Cache::forget('tenant_' . tenant('id') . '_product_' . $product->id);
        Cache::forget('tenant_' . tenant('id') . '_product_' . $product->slug);

        return response()->json([
            'message' => 'Review submitted successfully and is pending approval.',
            'review' => $review,
        ], 201);
    }
}
