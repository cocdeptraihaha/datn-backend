<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateCancellationRefundRecipientRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Orders\CancellationRefundRecipientService;
use App\Support\CustomerRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerCancellationRefundController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private readonly CancellationRefundRecipientService $recipients) {}

    public function show(Request $request, string $orderNumber): JsonResponse
    {
        return ApiResponse::item($this->recipients->forCustomer(CustomerRequest::customer($request), $orderNumber), headers: self::PRIVATE_HEADERS);
    }

    public function update(UpdateCancellationRefundRecipientRequest $request, string $orderNumber): JsonResponse
    {
        try {
            $data = $this->recipients->updateForCustomer(CustomerRequest::customer($request), $orderNumber, $request->validated());
        } catch (CheckoutException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status, self::PRIVATE_HEADERS);
        }

        return ApiResponse::entity($data, 'Đã lưu thông tin nhận hoàn tiền.', headers: self::PRIVATE_HEADERS);
    }
}
