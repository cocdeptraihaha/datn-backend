<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\OrderRefund;
use App\Models\UserTenant;
use App\Services\Orders\CancellationRefundRecipientService;
use App\Services\Orders\OrderRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderRefundController extends Controller
{
    public function __construct(private readonly OrderRefundService $refunds) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refund_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $query = OrderRefund::query()->with('order:id,order_number');

        if (isset($validated['refund_id'])) {
            $query->whereKey((int) $validated['refund_id']);
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('order_id')) {
            $query->where('order_id', $request->integer('order_id'));
        }

        if ($request->filled('is_sandbox')) {
            $query->where('is_sandbox', $request->boolean('is_sandbox'));
        }

        $refunds = $query->latest('id')
            ->paginate((int) $request->input('per_page', 15))
            ->through(fn (OrderRefund $refund) => $refund->toApiArray());

        return ApiResponse::paginated($refunds);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
            'return_id' => ['nullable', 'integer'],
        ]);

        try {
            $refund = $this->refunds->requestRefund(
                $id,
                (int) $request->user()->id,
                (int) $validated['amount'],
                (string) $validated['reason'],
                isset($validated['return_id']) ? (int) $validated['return_id'] : null,
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity(
            $refund->load('order:id,order_number')->toApiArray(),
            'Đã lập yêu cầu hoàn tiền.',
            [],
            201,
        );
    }

    public function recipient(Request $request, int $id, CancellationRefundRecipientService $recipients): JsonResponse
    {
        if (($denied = $this->ownerOnly($request)) !== null) {
            return $denied;
        }

        return ApiResponse::item($recipients->forOwner($id), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (($denied = $this->ownerOnly($request)) !== null) {
            return $denied;
        }

        try {
            $refund = $this->refunds->approve($id, (int) $request->user()->id);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity(
            $refund->load('order:id,order_number')->toApiArray(),
            'Đã duyệt yêu cầu hoàn tiền.',
        );
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (($denied = $this->ownerOnly($request)) !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $refund = $this->refunds->reject(
                $id,
                (int) $request->user()->id,
                (string) $validated['reason'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity(
            $refund->load('order:id,order_number')->toApiArray(),
            'Đã từ chối yêu cầu hoàn tiền.',
        );
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        if (($denied = $this->ownerOnly($request)) !== null) {
            return $denied;
        }

        $request->merge([
            'reference' => is_string($request->input('reference')) ? trim($request->input('reference')) : $request->input('reference'),
            'proof_note' => is_string($request->input('proof_note')) ? trim($request->input('proof_note')) : $request->input('proof_note'),
        ]);

        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:120'],
            'proof_note' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $refund = $this->refunds->confirm(
                $id,
                (int) $request->user()->id,
                (string) $validated['reference'],
                (string) $validated['proof_note'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity(
            $refund->load('order:id,order_number')->toApiArray(),
            'Đã xác nhận hoàn tiền.',
        );
    }

    private function ownerOnly(Request $request): ?JsonResponse
    {
        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            $membership = UserTenant::query()
                ->where('user_id', $request->user()?->id)
                ->where('tenant_id', tenant('id'))
                ->first();
        }

        if (! $membership || (string) $membership->role !== 'owner') {
            return response()->json([
                'message' => 'Forbidden: Chỉ chủ cửa hàng được thực hiện thao tác hoàn tiền.',
            ], 403);
        }

        return null;
    }

    private function exceptionResponse(CheckoutException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'code' => $exception->reason,
        ], $exception->status);
    }
}
