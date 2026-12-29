<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateCancellationRefundRecipientRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Orders\RefundRecipientLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class RefundRecipientLinkController extends Controller
{
    public function inspect(Request $request, RefundRecipientLinkService $links): JsonResponse
    {
        return ApiResponse::item($links->inspect($request->json('token')), headers: RefundRecipientLinkService::HEADERS);
    }

    public function submit(Request $request, RefundRecipientLinkService $links): JsonResponse
    {
        // Only accept the token in the JSON body (not URLs, cookies or redirects).
        $token = $request->json('token');
        $links->inspect($token);
        $validator = Validator::make($request->json()->all(), (new UpdateCancellationRefundRecipientRequest)->rules());
        if ($validator->fails()) {
            return response()->json(['message' => 'Vui lòng kiểm tra thông tin nhận tiền.', 'errors' => $validator->errors()], 422, RefundRecipientLinkService::HEADERS);
        }

        $data = $validator->validated();
        $links->submit($token, [
            'bank_name' => trim($data['bank_name']),
            'bank_account_number' => $data['bank_account_number'],
            'bank_account_holder' => trim($data['bank_account_holder']),
        ]);

        return ApiResponse::item(['submitted' => true], headers: RefundRecipientLinkService::HEADERS);
    }
}
