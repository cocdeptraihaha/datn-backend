<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Tenant\SitePageService;
use Illuminate\Http\JsonResponse;

class SitePageController extends Controller
{
    public function show(string $slug, SitePageService $service): JsonResponse
    {
        $page = $service->publishedPage($slug);

        if ($page === null) {
            return response()->json(['message' => 'Trang chưa được xuất bản.'], 404);
        }

        // `publishedPage` chỉ chứa dữ liệu đã publish — draft_data không bao giờ
        // được lọt ra endpoint công khai.
        return ApiResponse::item($page);
    }

    public function theme(SitePageService $service): JsonResponse
    {
        return ApiResponse::item($service->publishedStorefrontAppearance());
    }

    /**
     * Resolve the published product layout for the current tenant:
     * product > category > shop > null (storefront hardcoded fallback).
     */
    public function productLayout(string $identifier, SitePageService $service): JsonResponse
    {
        return ApiResponse::item($service->publishedProductLayout($identifier));
    }
}
