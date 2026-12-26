<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Services\Orders\CustomerOrderActionService;
use App\Services\Orders\OrderServiceRequestService;
use App\Support\CustomerRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerOrderActionController extends Controller
{
    public function __construct(
        private readonly CustomerOrderActionService $actions,
        private readonly OrderServiceRequestService $requests,
    ) {}

    public function actions(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->ownedOrder($request, $orderNumber);

        return ApiResponse::item($this->actions->actions($order));
    }

    public function cancel(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->ownedOrder($request, $orderNumber);

        try {
            $order = $this->actions->cancel($order);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity(OrderResource::make($order), 'Đã hủy đơn hàng.');
    }

    public function storeRequest(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->ownedOrder($request, $orderNumber);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['return', 'refund'])],
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required_if:type,return', 'array', 'min:1'],
            'items.*.order_item_id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'amount_dong' => ['required_if:type,refund', 'integer', 'min:1'],
        ]);

        try {
            $serviceRequest = $this->requests->create($order, $validated);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($serviceRequest->toApiArray(), 'Đã gửi yêu cầu.', [], 201);
    }

    private function ownedOrder(Request $request, string $orderNumber): Order
    {
        return CustomerRequest::customer($request)->orders()
            ->where('order_number', $orderNumber)
            ->firstOrFail();
    }

    private function exceptionResponse(CheckoutException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'code' => $exception->reason,
        ], $exception->status);
    }
}
