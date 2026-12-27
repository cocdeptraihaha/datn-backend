<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Platform\SystemHealthReadModel;
use Illuminate\Http\JsonResponse;

class SystemHealthController extends Controller
{
    public function __construct(private readonly SystemHealthReadModel $snapshots) {}

    public function index(): JsonResponse
    {
        return ApiResponse::item($this->snapshots->latest(), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function snapshots(): JsonResponse
    {
        return ApiResponse::item($this->snapshots->dashboard(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
