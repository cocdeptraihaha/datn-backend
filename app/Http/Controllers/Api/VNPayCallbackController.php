<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\Payment\VNPayService;
use App\Services\Payment\VNPaySettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VNPayCallbackController extends Controller
{
    public function __construct(
        private readonly VNPaySettlementService $settlements,
    ) {}

    /**
     * Legacy VNPay callback reached via both GET and POST. The response stays
     * flat because the storefront reads success/message/order at the root.
     */
    public function __invoke(Request $request, VNPayService $vnPayService): JsonResponse
    {
        $inputData = $request->all();

        if (empty($inputData['vnp_TxnRef']) || ! $vnPayService->verifyResponse($inputData)) {
            return response()->json([
                'success' => false,
                'message' => 'Chữ ký không hợp lệ',
            ], 400);
        }

        $orderNumber = (string) $inputData['vnp_TxnRef'];
        $responseCode = (string) ($inputData['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string) ($inputData['vnp_TransactionStatus'] ?? '');
        $transactionId = trim((string) ($inputData['vnp_TransactionNo'] ?? ''));

        $order = Order::where('order_number', $orderNumber)->where('payment_method', 'vnpay')->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn hàng không tồn tại',
            ], 404);
        }

        if ($responseCode !== '00' || $transactionStatus !== '00') {
            return response()->json([
                'success' => false,
                'message' => 'Giao dịch VNPAY không thành công hoặc bị hủy',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        if ($transactionId === '') {
            $this->settlements->recordReconciliation($order, 'missing_transaction', null, null, $responseCode);

            return response()->json([
                'success' => false,
                'message' => 'Giao dịch VNPAY thiếu mã giao dịch',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        $amount = $this->vnpayAmountDong($inputData['vnp_Amount'] ?? null);
        $expected = $order->grandTotalDong();

        if ($amount === null || $amount !== $expected) {
            $this->settlements->recordReconciliation($order, 'amount_mismatch', $transactionId, $amount, $responseCode);

            return response()->json([
                'success' => false,
                'message' => 'Số tiền VNPAY không khớp với đơn hàng',
                'order' => OrderResource::make($order),
                'response_code' => $responseCode,
            ], 422);
        }

        $result = $this->settlements->settle($order, $transactionId, $amount, $responseCode);

        if ($result['state'] === 'paid' || $result['state'] === 'replayed') {
            return response()->json([
                'success' => true,
                'message' => 'Thanh toán VNPAY thành công',
                'order' => OrderResource::make($result['order']),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Giao dịch VNPAY không hợp lệ hoặc đã được xử lý',
            'order' => OrderResource::make($result['order']),
            'response_code' => $responseCode,
        ], 422);
    }

    private function vnpayAmountDong(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/\A\d{1,15}\z/', $value) !== 1) {
            return null;
        }

        $cents = (int) $value;

        return $cents % 100 === 0 ? intdiv($cents, 100) : null;
    }
}
