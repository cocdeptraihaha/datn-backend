<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\CodSettlement;
use App\Models\UserTenant;
use App\Services\Orders\CodSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CodSettlementController extends Controller
{
    public function __construct(private readonly CodSettlementService $settlements) {}

    public function index(Request $request): JsonResponse
    {
        if (($denied = $this->ownerOrAdminOnly($request)) !== null) {
            return $denied;
        }

        $query = CodSettlement::query()->with('items.order:id,order_number');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        $settlements = $query->latest('id')
            ->paginate((int) $request->input('per_page', 15))
            ->through(fn (CodSettlement $settlement) => $settlement->toApiArray());

        return ApiResponse::paginated($settlements);
    }

    public function store(Request $request): JsonResponse
    {
        if (($denied = $this->ownerOrAdminOnly($request)) !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['required', 'integer', 'distinct'],
            'received_amount' => ['required', 'integer', 'min:0'],
            'reference' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $settlement = $this->settlements->create(
                $validated['order_ids'],
                (int) $validated['received_amount'],
                (string) $validated['reference'],
                isset($validated['note']) ? (string) $validated['note'] : null,
                (int) $request->user()->id,
            );
        } catch (CheckoutException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status);
        }

        $message = $settlement->status === CodSettlement::MATCHED
            ? 'Đã đối soát COD theo đợt.'
            : 'Đã ghi nhận đối soát COD có chênh lệch; chưa ghi nhận tiền cho đơn.';

        return ApiResponse::entity($settlement->toApiArray(), $message, [], 201);
    }

    private function ownerOrAdminOnly(Request $request): ?JsonResponse
    {
        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            $membership = UserTenant::query()
                ->where('user_id', $request->user()?->id)
                ->where('tenant_id', tenant('id'))
                ->first();
        }

        if (! $membership || ! in_array((string) $membership->role, ['owner', 'admin'], true)) {
            return response()->json([
                'message' => 'Forbidden: Chỉ chủ cửa hàng hoặc quản trị viên được đối soát COD.',
            ], 403);
        }

        return null;
    }
}
