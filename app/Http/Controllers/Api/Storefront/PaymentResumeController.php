<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Support\CustomerRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentResumeController extends Controller
{
    public function store(Request $request, string $id): JsonResponse
    {
        if (! ctype_digit($id)) {
            abort(404);
        }

        $orderId = (int) $id;
        $customer = CustomerRequest::customer($request);

        if ($customer->orders()->whereKey($orderId)->first() === null) {
            abort(404);
        }

        $outcome = DB::transaction(function () use ($orderId): array {
            $payment = BankHubPayment::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                return ['status' => 'missing'];
            }

            $order = Order::query()->lockForUpdate()->find($orderId);

            if ($order === null
                || $order->payment_method !== 'banking'
                || ! in_array($order->status, ['open', 'confirmed'], true)
                || $order->financial_status !== 'pending'
                || $order->fulfillment_status !== 'unfulfilled'
                || $payment->transaction_id !== null
                || $payment->paid_at !== null) {
                return ['status' => 'unavailable'];
            }

            if ($payment->expires_at !== null && $payment->expires_at->lte(now())) {
                return ['status' => 'expired'];
            }

            $nonce = bin2hex(random_bytes(32));
            $token = hash_hmac('sha256', $nonce, (string) config('app.key'));

            $payment->update([
                'token_hash' => hash('sha256', $token),
                'token_nonce' => $nonce,
            ]);

            return [
                'status' => 'ok',
                'order' => $order,
                'token' => $token,
                'expires_at' => $payment->expires_at,
            ];
        });

        if ($outcome['status'] === 'missing') {
            abort(404);
        }

        if ($outcome['status'] === 'expired') {
            return response()->json([
                'message' => 'Thời hạn thanh toán của đơn đã hết. Vui lòng đặt lại đơn mới.',
                'code' => 'payment_expired',
            ], 409);
        }

        if ($outcome['status'] === 'unavailable') {
            return response()->json([
                'message' => 'Đơn hàng không còn có thể thanh toán trực tuyến.',
                'code' => 'payment_not_resumable',
            ], 409);
        }

        /** @var Order $order */
        $order = $outcome['order']->load('items');

        return ApiResponse::entity(
            OrderResource::make($order),
            'Đã làm mới phiên thanh toán.',
            [
                'payment_url' => null,
                'bank_hub_payment_token' => $outcome['token'],
                'expires_at' => $outcome['expires_at']?->toIso8601String(),
            ],
            200,
            ['Cache-Control' => 'no-store'],
        );
    }
}
