<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ProcessReturnRequest;
use App\Http\Resources\OrderReturnResource;
use App\Http\Responses\ApiResponse;
use App\Models\OrderReturn;
use App\Services\Returns\ReturnService;
use App\Services\Tenant\DashboardCache;
use Exception;
use Illuminate\Database\QueryException;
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
        $validated = $request->validated();
        $items = array_key_exists('items', $validated) ? $validated['items'] : null;

        try {
            $orderReturn = $this->returnService->processReturn(
                (int) $orderId,
                $request->validated('reason'),
                $request->validated('status') ?? 'pending',
                $request->validated('image_media_ids') ?? [],
                $items,
                $request->validated('idempotency_key')
            );

            DashboardCache::forget();

            return ApiResponse::entity(
                OrderReturnResource::make($orderReturn),
                'Return processed successfully',
                [],
                201,
            );
        } catch (QueryException $e) {
            return response()->json(['message' => 'Hệ thống đang bận, vui lòng thử lại.', 'code' => 'retryable'], 503);
        } catch (CheckoutException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], $e->status);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function restockReturn($returnId): JsonResponse
    {
        try {
            $orderReturn = $this->returnService->restockReturn((int) $returnId);

            DashboardCache::forget();

            return ApiResponse::entity(OrderReturnResource::make($orderReturn), 'Return restocked successfully');
        } catch (QueryException $e) {
            return response()->json(['message' => 'Hệ thống đang bận, vui lòng thử lại.', 'code' => 'retryable'], 503);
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
