<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ProcessReturnRequest;
use App\Http\Resources\OrderReturnResource;
use App\Http\Responses\ApiResponse;
use App\Models\OrderReturn;
use App\Services\ReturnService;
use App\Services\Tenant\DashboardCache;
use Exception;
use Illuminate\Http\JsonResponse;

class ReturnController extends Controller
{
    protected ReturnService $returnService;

    public function __construct(ReturnService $returnService)
    {
        $this->returnService = $returnService;
    }

    public function processReturn(ProcessReturnRequest $request, $orderId): JsonResponse
    {
        try {
            $orderReturn = $this->returnService->processReturn(
                (int) $orderId,
                $request->validated('reason'),
                $request->validated('status') ?? 'pending',
                $request->validated('image_media_ids') ?? []
            );

            DashboardCache::forget();

            return ApiResponse::entity(
                OrderReturnResource::make($orderReturn),
                'Return processed successfully',
                [],
                201,
            );
        } catch (Exception $e) {
            // Giữ nguyên key `error` và 400 của bản gốc.
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function restockReturn($returnId): JsonResponse
    {
        try {
            $orderReturn = $this->returnService->restockReturn((int) $returnId);

            DashboardCache::forget();

            return ApiResponse::entity(OrderReturnResource::make($orderReturn), 'Return restocked successfully');
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function index(): JsonResponse
    {
        return ApiResponse::paginated(
            OrderReturn::with('order')->latest()->paginate(20)
                ->through(fn (OrderReturn $orderReturn) => OrderReturnResource::make($orderReturn)->resolve()),
        );
    }
}
