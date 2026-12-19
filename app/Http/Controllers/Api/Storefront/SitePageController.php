<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\SitePage\SitePageService;
use Illuminate\Http\JsonResponse;

class SitePageController extends Controller
{
    public function show(string $slug, SitePageService $service): JsonResponse
    {
        $page = $service->publishedPage($slug);

        if ($page === null) {
            return response()->json(['message' => 'Trang chưa được xuất bản.'], 404);
        }

        return ApiResponse::item($page);
    }

    public function theme(SitePageService $service): JsonResponse
    {
        return ApiResponse::item($service->publishedStorefrontAppearance());
    }

    public function productLayout(string $identifier, SitePageService $service): JsonResponse
    {
        return ApiResponse::item($service->publishedProductLayout($identifier));
    }
}
