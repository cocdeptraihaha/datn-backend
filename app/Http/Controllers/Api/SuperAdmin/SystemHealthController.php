<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Platform\SystemHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemHealthController extends Controller
{
    public function __construct(private readonly SystemHealthService $health) {}

    public function index(): JsonResponse
    {
        return ApiResponse::item($this->health->collect());
    }

    public function check(Request $request): JsonResponse
    {
        return ApiResponse::item($this->health->collect($request->user()));
    }
}
