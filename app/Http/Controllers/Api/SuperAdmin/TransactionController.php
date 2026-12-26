<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use App\Services\Platform\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|string|max:255',
            'type' => 'nullable|string|in:payment,refund',
            'status' => 'nullable|string|in:pending,succeeded,failed',
            'platform_invoice_id' => 'nullable|integer|min:1',
            'transaction_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = SaasTransaction::query()->orderByDesc('id');

        foreach (['tenant_id', 'type', 'status', 'platform_invoice_id'] as $field) {
            if (($validated[$field] ?? null) !== null) {
                $query->where($field, $validated[$field]);
            }
        }

        if (($validated['transaction_id'] ?? null) !== null) {
            $query->whereKey((int) $validated['transaction_id']);
        }
        if (($validated['platform_invoice_id'] ?? null) !== null) {
            // An exact invoice link must not attach a transaction from a
            // different tenant, even if its invoice ID was recorded incorrectly.
            $query->whereIn('tenant_id', PlatformInvoice::query()
                ->whereKey((int) $validated['platform_invoice_id'])->select('tenant_id'));
        }

        return ApiResponse::paginated(
            $query->paginate((int) ($validated['per_page'] ?? 15), ['*'], 'page', $validated['page'] ?? 1)
                ->withQueryString()
                ->through(fn (SaasTransaction $transaction) => $this->billing->transactionRow($transaction)),
        );
    }

    public function show(SaasTransaction $transaction): JsonResponse
    {
        return ApiResponse::item($this->billing->transactionRow($transaction) + [
            'payload' => $transaction->payload,
        ]);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|string|in:open,resolved',
            'tenant_id' => 'nullable|string|max:255',
            'platform_invoice_id' => 'nullable|integer|min:1',
            'reconciliation_id' => 'nullable|integer|min:1',
        ]);

        return ApiResponse::collection($this->billing->reconciliationRows(
            $validated['status'] ?? null,
            $validated['tenant_id'] ?? null,
            isset($validated['platform_invoice_id']) ? (int) $validated['platform_invoice_id'] : null,
            isset($validated['reconciliation_id']) ? (int) $validated['reconciliation_id'] : null,
        ));
    }
}
