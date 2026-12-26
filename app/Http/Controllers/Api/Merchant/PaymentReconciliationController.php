<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentReconciliationResource;
use App\Http\Responses\ApiResponse;
use App\Models\PaymentReconciliation;
use App\Models\PaymentReconciliationAudit;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentReconciliationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in([
                PaymentReconciliation::OPEN,
                PaymentReconciliation::RESOLVED,
                PaymentReconciliation::DISMISSED,
            ])],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PaymentReconciliation::query()->with('order:id,order_number');

        $status = $validated['status'] ?? PaymentReconciliation::OPEN;
        if ($status === PaymentReconciliation::OPEN) {
            $query->open();
        } else {
            $query->where('status', $status);
        }

        if (($validated['order_id'] ?? null) !== null) {
            $query->where('order_id', $validated['order_id']);
        }

        return ApiResponse::paginated(
            $query->latest('id')
                ->paginate((int) ($validated['per_page'] ?? 15))
                ->through(fn (PaymentReconciliation $row) => PaymentReconciliationResource::make($row)->resolve()),
        );
    }

    public function show(int $id): JsonResponse
    {
        $row = PaymentReconciliation::query()
            ->with(['order:id,order_number', 'audits'])
            ->findOrFail($id);

        return ApiResponse::item(PaymentReconciliationResource::make($row));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'assignee_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'string', Rule::in([
                PaymentReconciliation::OPEN,
                PaymentReconciliation::RESOLVED,
                PaymentReconciliation::DISMISSED,
            ])],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $tenantId = (string) (tenant('id') ?? $request->attributes->get('tenant_membership')->tenant_id ?? '');
        $actorId = $request->user()?->id;

        $row = DB::transaction(function () use ($id, $validated, $tenantId, $actorId) {
            $row = PaymentReconciliation::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            $targetStatus = $validated['status'] ?? $row->status;
            $targetAssignee = array_key_exists('assignee_id', $validated)
                ? $validated['assignee_id']
                : $row->assignee_id;
            $reason = array_key_exists('reason', $validated) ? $validated['reason'] : $row->reason;

            if ($targetStatus !== PaymentReconciliation::OPEN
                && trim((string) $reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => ['Cần ghi lý do khi đóng hoặc bỏ qua ngoại lệ đối soát.'],
                ]);
            }

            if ($targetAssignee !== null) {
                $belongs = UserTenant::query()
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $targetAssignee)
                    ->exists();

                if (! $belongs) {
                    throw ValidationException::withMessages([
                        'assignee_id' => ['Người được phân công không thuộc cửa hàng này.'],
                    ]);
                }
            }

            $from = [
                'status' => $row->status,
                'assignee_id' => $row->assignee_id,
            ];

            $updates = [
                'status' => $targetStatus,
                'assignee_id' => $targetAssignee,
                'reason' => $reason,
            ];

            if ($targetStatus === PaymentReconciliation::OPEN) {
                $updates['resolved_at'] = null;
                $updates['resolved_by'] = null;
            } elseif ($row->status !== $targetStatus || $row->resolved_at === null) {
                $updates['resolved_at'] = now();
                $updates['resolved_by'] = $actorId;
            }

            $row->fill($updates)->save();

            PaymentReconciliationAudit::create([
                'payment_reconciliation_id' => $row->id,
                'actor_id' => $actorId,
                'action' => 'updated',
                'from_status' => $from['status'],
                'to_status' => $row->status,
                'from_assignee_id' => $from['assignee_id'],
                'to_assignee_id' => $row->assignee_id,
                'reason' => $validated['reason'] ?? null,
            ]);

            return $row;
        });

        $row->load(['order:id,order_number', 'audits']);

        return ApiResponse::entity(
            PaymentReconciliationResource::make($row),
            'Đã cập nhật đối soát thanh toán.',
        );
    }
}
