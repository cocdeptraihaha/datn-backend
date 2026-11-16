<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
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

        return response()->json(['page' => $page]);
    }
}
