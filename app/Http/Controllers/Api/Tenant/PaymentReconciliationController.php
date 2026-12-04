<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentReconciliationResource;
use App\Http\Responses\ApiResponse;
use App\Models\PaymentReconciliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Merchant-facing list of payment reconciliation exceptions (duplicate/late/
 * under/over payment, wrong account). Read-only: resolving is an explicit
 * follow-up that never mutates an order by itself.
 */
class PaymentReconciliationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PaymentReconciliation::query()->with('order:id,order_number');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        } else {
            $query->where('status', PaymentReconciliation::OPEN);
        }

        if ($request->filled('order_id')) {
            $query->where('order_id', $request->integer('order_id'));
        }

        return ApiResponse::paginated(
            $query->latest('id')
                ->paginate((int) $request->input('per_page', 15))
                ->through(fn (PaymentReconciliation $row) => PaymentReconciliationResource::make($row)->resolve()),
        );
    }
}
