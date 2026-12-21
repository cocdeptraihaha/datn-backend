<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Services\Orders\OrderServiceRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderServiceRequestController extends Controller
{
    public function __construct(private readonly OrderServiceRequestService $requests) {}

    public function index(int $id): JsonResponse
    {
        $order = Order::query()->findOrFail($id);

        $items = OrderServiceRequest::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (OrderServiceRequest $request) => $request->toApiArray())
            ->all();

        return ApiResponse::collection($items);
    }

    public function decide(Request $request, int $id, int $requestId): JsonResponse
    {
        $order = Order::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'decision_note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $serviceRequest = $this->requests->decide(
                $order,
                $requestId,
                (string) $validated['status'],
                $validated['decision_note'] ?? null,
            );
        } catch (CheckoutException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status);
        }

        return ApiResponse::entity($serviceRequest->toApiArray(), 'Đã xử lý yêu cầu.');
    }
}
