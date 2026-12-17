<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Platform\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantAnnouncementController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::collection($this->support->tenantAnnouncements((string) tenant('id')));
    }
}
