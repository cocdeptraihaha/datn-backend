<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AfterSaleEvidence;
use App\Models\AfterSaleRequest;
use App\Models\UserTenant;
use App\Services\AfterSales\AfterSaleEvidenceService;
use App\Services\AfterSales\AfterSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AfterSaleController extends Controller
{
    public function __construct(
        private readonly AfterSaleService $service,
        private readonly AfterSaleEvidenceService $evidence,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(AfterSaleRequest::STATUSES)],
            'status_group' => ['nullable', 'string', Rule::in(array_keys(AfterSaleRequest::STATUS_GROUPS))],
            'type' => ['nullable', 'string', Rule::in(AfterSaleRequest::TYPES)],
            'search' => ['nullable', 'string', 'max:120'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $context = $this->context($request);
        $result = $this->service->paginate($validated, $context['viewer']);

        return ApiResponse::paginated($result['paginator'], $result['meta']);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $context = $this->context($request);
        AfterSaleRequest::query()->findOrFail($id);

        return ApiResponse::item($this->service->present(AfterSaleRequest::query()->findOrFail($id), $context['viewer']));
    }

    public function decision(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['accept', 'reject'])],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->decide(
                $id,
                $context['actor_id'],
                $context['role'],
                $context['permissions'],
                $validated['decision'],
                $validated['note'] ?? null,
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xử lý yêu cầu.');
    }

    public function markReceived(Request $request, int $id): JsonResponse
    {
        $context = $this->context($request);

        try {
            $data = $this->service->markReceived($id, $context['actor_id'], $context['permissions'], $context['viewer']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xác nhận nhận hàng trả.');
    }

    public function inspect(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.received_quantity' => ['required', 'integer', 'min:0'],
            'lines.*.restock' => ['sometimes', 'boolean'],
            'inspection_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->inspect(
                $id,
                $context['actor_id'],
                $context['permissions'],
                $validated['lines'],
                $validated['inspection_note'] ?? null,
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã ghi nhận kiểm hàng.');
    }

    public function proposeConversion(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'refund_amount_dong' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->proposeConversion(
                $id,
                $context['actor_id'],
                $context['role'],
                (int) $validated['refund_amount_dong'],
                $validated['note'] ?? null,
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã gửi đề nghị chuyển sang trả hàng và hoàn tiền.');
    }

    public function shipReplacement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'carrier' => ['required', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:120'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->shipReplacement(
                $id,
                $context['actor_id'],
                trim((string) $validated['carrier']),
                trim((string) $validated['tracking_number']),
                $context['permissions'],
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xác nhận gửi hàng thay thế.');
    }

    public function confirmReplacementDelivered(Request $request, int $id): JsonResponse
    {
        $context = $this->context($request);

        try {
            $data = $this->service->confirmReplacementDelivered($id, $context['actor_id'], $context['permissions'], $context['viewer']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xác nhận giao hàng thay thế thành công.');
    }

    public function adjustRefundAmount(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'amount_dong' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->adjustRefundAmount(
                $id,
                $context['actor_id'],
                $context['role'],
                (int) $validated['amount_dong'],
                $validated['note'] ?? null,
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã điều chỉnh số tiền hoàn.');
    }

    public function startRefund(Request $request, int $id): JsonResponse
    {
        $context = $this->context($request);

        try {
            $data = $this->service->startRefund($id, $context['actor_id'], $context['role'], $context['viewer']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã bắt đầu hoàn tiền và khóa thông tin tài khoản.');
    }

    public function confirmRefund(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'bank_transaction_code' => ['required', 'string', 'max:120'],
            'transfer_receipt_evidence_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->confirmRefund($id, $context['actor_id'], $context['role'], $validated, $context['viewer']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xác nhận hoàn tiền.');
    }

    public function reportRefundFailure(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'string', Rule::in(['failed', 'unknown'])],
            'reason' => ['required', 'string', 'max:1000'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $context = $this->context($request);

        try {
            $data = $this->service->reportRefundFailure(
                $id,
                $context['actor_id'],
                $context['role'],
                (string) $validated['outcome'],
                (string) $validated['reason'],
                $context['viewer'],
            );
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã ghi nhận kết quả chuyển khoản.');
    }

    public function reconcileRefund(Request $request, int $id): JsonResponse
    {
        $outcome = (string) $request->input('outcome');
        $rules = [
            'outcome' => ['required', 'string', Rule::in(['failed', 'succeeded'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'bank_transaction_code' => ['nullable', 'string', 'max:120'],
            'transfer_receipt_evidence_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
            'confirmed' => ['sometimes', 'accepted'],
        ];

        if ($outcome === 'failed') {
            $rules['reason'] = ['required', 'string', 'max:1000'];
        } elseif ($outcome === 'succeeded') {
            $rules['bank_transaction_code'] = ['required', 'string', 'max:120'];
            $rules['transfer_receipt_evidence_id'] = ['required', 'integer', 'min:1'];
            $rules['confirmed'] = ['required', 'accepted'];
        }

        $validated = $request->validate($rules);
        $context = $this->context($request);

        try {
            $data = $this->service->reconcileRefund($id, $context['actor_id'], $context['role'], $validated, $context['viewer']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã xử lý đối soát hoàn tiền.');
    }

    public function uploadReceipt(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);
        $context = $this->context($request);

        try {
            $evidence = $this->evidence->storeMerchantReceipt($request->file('file'), $context['actor_id']);
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity([
            'id' => (int) $evidence->id,
            'kind' => (string) $evidence->kind,
            'mime_type' => (string) $evidence->mime_type,
            'size_bytes' => (int) $evidence->size_bytes,
            'original_name' => $evidence->original_name,
            'created_at' => $evidence->created_at?->toIso8601String(),
        ], 'Đã tải lên chứng từ chuyển khoản.', [], 201);
    }

    public function evidenceFile(Request $request, int $id): Response
    {
        $context = $this->context($request);
        $evidence = AfterSaleEvidence::query()->findOrFail($id);
        $isOwner = $context['role'] === 'owner';

        if ($evidence->kind === AfterSaleEvidence::KIND_REFUND_RECEIPT && ! $isOwner) {
            abort(403, 'Forbidden: Chỉ chủ cửa hàng được xem chứng từ chuyển khoản.');
        }

        if (! $this->evidence->merchantCanView($evidence, $isOwner)) {
            abort(404);
        }

        return $this->evidence->stream($evidence);
    }

    public function report(Request $request): JsonResponse
    {
        $rules = [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];

        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }

        $validated = $request->validate($rules);

        return ApiResponse::item($this->service->report($validated));
    }

    /**
     * @return array{actor_id:int, role:string, permissions:array<int,string>, viewer:array<string,mixed>}
     */
    private function context(Request $request): array
    {
        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            $membership = UserTenant::query()
                ->where('user_id', $request->user()?->id)
                ->where('tenant_id', tenant('id'))
                ->firstOrFail();
        }

        $role = (string) $membership->role;
        $permissions = $membership->effectivePermissions();
        $actorId = (int) $request->user()->id;

        return [
            'actor_id' => $actorId,
            'role' => $role,
            'permissions' => $permissions,
            'viewer' => [
                'type' => 'merchant',
                'role' => $role,
                'user_id' => $actorId,
                'permissions' => $permissions,
            ],
        ];
    }

    private function exceptionResponse(CheckoutException $exception): JsonResponse
    {
        $body = ['message' => $exception->getMessage(), 'code' => $exception->reason];

        if ($exception->context !== []) {
            $body['details'] = $exception->context;
        }

        if (isset($exception->context['required_permissions'])) {
            $body['required_permissions'] = $exception->context['required_permissions'];
        }

        return response()->json($body, $exception->status);
    }
}
