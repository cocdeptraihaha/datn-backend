<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Services\Payment\BankHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class BankHubCheckoutController extends Controller
{
    public function availability(BankHubService $bankHub): JsonResponse
    {
        return ApiResponse::item(['available' => $bankHub->available()])
            ->header('Cache-Control', 'no-store');
    }

    public function status(Request $request, BankHubService $bankHub): JsonResponse
    {
        $payment = $this->paymentFor($request);
        $order = $payment->order;

        $orderNumber = $request->query('order_number');
        if (is_string($orderNumber) && $orderNumber !== '') {
            abort_unless(hash_equals($order->order_number, $orderNumber), 404);
        }

        $expired = $order->financial_status !== 'paid' && $order->status !== 'cancelled' && $payment->isExpired();

        $status = $order->status === 'cancelled'
            ? 'cancelled'
            : ($order->financial_status === 'paid' ? 'paid' : ($expired ? 'expired' : 'pending'));

        return ApiResponse::item([
            'order_number' => $order->order_number,
            'status' => $status,
            'qr_url' => $status === 'pending' ? $this->qrUrl($payment) : null,
            'amount_vnd' => $payment->amount_vnd,
            'bank_name' => $payment->bank_name,
            'account_number' => $payment->account_number,
            'account_holder' => $payment->account_holder,
            'transfer_code' => $payment->transferContent(),
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'simulation_state' => $payment->simulationState(),
            'simulation_reference' => $payment->simulation_reference,
            'can_simulate' => $this->canSimulate($payment, $bankHub),
        ])->header('Cache-Control', 'no-store');
    }

    public function simulate(Request $request, BankHubService $bankHub): JsonResponse
    {
        abort_unless($bankHub->simulationEnabled(), 404);

        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:64'],
        ]);

        $payment = $this->paymentFor($request);
        $order = $payment->order;

        abort_unless(hash_equals($order->order_number, (string) $validated['order_number']), 404);
        abort_unless($this->eligibleForSimulation($payment, $bankHub), 404);

        $claimed = DB::transaction(function () use ($payment) {
            $locked = BankHubPayment::query()->where('order_id', $payment->order_id)
                ->lockForUpdate()->first();
            if ($locked === null || $locked->transaction_id !== null) {
                return null;
            }

            $lockedOrder = Order::query()->lockForUpdate()->find($locked->order_id);
            if ($lockedOrder === null
                || $lockedOrder->payment_method !== 'banking'
                || $lockedOrder->status === 'cancelled'
                || $lockedOrder->financial_status !== 'pending'
                || $locked->isExpired()) {
                return null;
            }

            if (in_array($locked->simulationState(), ['requested', 'accepted', 'uncertain'], true)) {
                return false;
            }

            BankHubPayment::query()->where('order_id', $locked->order_id)->update([
                'simulation_requested_at' => now(),
                'simulation_state' => 'requested',
                'simulation_reference' => null,
            ]);

            return BankHubPayment::query()->where('order_id', $locked->order_id)->first();
        });

        abort_if($claimed === null, 404);

        if ($claimed === false) {
            $current = BankHubPayment::query()->findOrFail($payment->order_id);

            return ApiResponse::item([
                'order_number' => $order->order_number,
                'accepted' => true,
                'duplicate' => true,
                'simulation_state' => $current->simulationState(),
                'simulation_reference' => $current->simulation_reference,
            ], 202)->header('Cache-Control', 'no-store');
        }

        $exception = null;
        $result = null;

        try {
            $result = $bankHub->simulate($claimed);
        } catch (Throwable $caught) {
            $exception = $caught;
        }

        $outcome = $exception !== null ? 'rejected' : ($result['outcome'] ?? 'uncertain');
        $reference = $exception !== null ? null : ($result['reference'] ?? null);

        $resolution = DB::transaction(function () use ($claimed, $outcome, $reference) {
            $locked = BankHubPayment::query()->where('order_id', $claimed->order_id)
                ->lockForUpdate()->first();

            if ($locked === null) {
                return ['accepted' => false, 'state' => 'rejected', 'reference' => null];
            }

            if ($locked->transaction_id !== null || $outcome === 'accepted') {
                $locked->update([
                    'simulation_state' => 'accepted',
                    'simulation_reference' => $reference,
                ]);

                return [
                    'accepted' => true,
                    'state' => $locked->simulationState(),
                    'reference' => $locked->simulation_reference,
                ];
            }
            if ($outcome === 'rejected') {
                $locked->update([
                    'simulation_requested_at' => null,
                    'simulation_state' => 'rejected',
                    'simulation_reference' => null,
                ]);

                return ['accepted' => false, 'state' => 'rejected', 'reference' => null];
            }

            $locked->update([
                'simulation_state' => 'uncertain',
                'simulation_reference' => null,
            ]);

            return ['accepted' => false, 'state' => 'uncertain', 'reference' => null];
        });

        if (! $resolution['accepted']) {
            if ($exception !== null) {
                throw $exception;
            }

            abort(502, $resolution['state'] === 'rejected'
                ? 'SePay Bank Hub sandbox không xử lý được yêu cầu.'
                : 'Chưa xác định được kết quả mô phỏng SePay. Vui lòng chờ IPN hoặc tra cứu trước khi thử lại.');
        }

        return ApiResponse::item([
            'order_number' => $order->order_number,
            'accepted' => true,
            'duplicate' => false,
            'simulation_state' => $resolution['state'],
            'simulation_reference' => $resolution['reference'],
        ], 202)->header('Cache-Control', 'no-store');
    }

    private function canSimulate(BankHubPayment $payment, BankHubService $bankHub): bool
    {
        if (! $this->eligibleForSimulation($payment, $bankHub)) {
            return false;
        }

        return in_array($payment->simulationState(), [null, 'rejected'], true);
    }

    private function eligibleForSimulation(BankHubPayment $payment, BankHubService $bankHub): bool
    {
        $order = $payment->order;

        if (! $bankHub->simulationEnabled()
            || $order === null
            || $order->payment_method !== 'banking'
            || $order->status === 'cancelled'
            || $order->financial_status !== 'pending'
            || $payment->transaction_id !== null
            || $payment->isExpired()) {
            return false;
        }

        $connection = $bankHub->eligibleConnection();

        return $connection !== null && $connection->account_xid === $payment->account_xid;
    }

    private function paymentFor(Request $request): BankHubPayment
    {
        $token = (string) $request->header('X-Payment-Token');
        abort_unless(preg_match('/\A[0-9a-f]{64}\z/', $token) === 1, 404);

        $payment = BankHubPayment::query()
            ->with('order')
            ->where('token_hash', hash('sha256', $token))
            ->first();
        abort_if($payment?->order === null, 404);

        return $payment;
    }

    private function qrUrl(BankHubPayment $payment): string
    {
        return 'https://vietqr.app/img?'.http_build_query([
            'acc' => $payment->account_number,
            'bank' => $payment->bank_bin,
            'amount' => $payment->amount_vnd,
            'des' => $payment->transferContent(),
            'template' => 'compact',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
