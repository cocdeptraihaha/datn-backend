<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SuperAdminPlatformInvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['paid', 'pending', 'failed'])],
            'tenant_id' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PlatformInvoice::query()
            ->select([
                'id',
                'tenant_id',
                'plan_id',
                'invoice_number',
                'amount',
                'status',
                'billing_start',
                'billing_end',
                'paid_at',
                'created_at',
            ])
            ->with(['tenant:id,data', 'plan:id,name'])
            ->orderByDesc('id');

        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        }

        if (($validated['tenant_id'] ?? null) !== null) {
            $query->where('tenant_id', $validated['tenant_id']);
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        $invoices = $query
            ->paginate($perPage, ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(function (PlatformInvoice $invoice) {
                $storeName = trim((string) ($invoice->tenant?->store_name ?? ''));

                return [
                    'id' => (int) $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => (string) $invoice->amount,
                    'status' => $invoice->status,
                    'billing_start' => $invoice->billing_start?->format('Y-m-d'),
                    'billing_end' => $invoice->billing_end?->format('Y-m-d'),
                    'paid_at' => $invoice->paid_at?->toIso8601String(),
                    'created_at' => $invoice->created_at?->toIso8601String(),
                    'tenant' => $invoice->tenant === null ? null : [
                        'id' => (string) $invoice->tenant->id,
                        'name' => $storeName !== '' ? $storeName : (string) $invoice->tenant->id,
                    ],
                    'plan' => $invoice->plan === null ? null : [
                        'id' => (int) $invoice->plan->id,
                        'name' => $invoice->plan->name,
                    ],
                ];
            });

        return ApiResponse::paginated($invoices);
    }
}
