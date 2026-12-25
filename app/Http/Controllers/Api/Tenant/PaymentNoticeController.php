<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PaymentNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentNoticeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $this->validateFilters($request);

        $query = PaymentNotice::query()
            ->where('recipient_type', PaymentNotice::RECIPIENT_SHOP);

        $this->applyFilters($query, $validated);

        return $this->paginatedResponse($query, $validated);
    }

    public function customer(Request $request): JsonResponse
    {
        $validated = $this->validateFilters($request);
        $customerId = (int) $request->user()->getAuthIdentifier();

        $query = PaymentNotice::query()
            ->where('recipient_type', PaymentNotice::RECIPIENT_CUSTOMER)
            ->where('customer_id', $customerId);

        $this->applyFilters($query, $validated);

        return $this->paginatedResponse($query, $validated);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'event' => ['nullable', 'string', Rule::in([PaymentNotice::EVENT_PAID, PaymentNotice::EVENT_REFUNDED])],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
    }

    /**
     * @param  Builder<PaymentNotice>  $query
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['event'])) {
            $query->where('event', $filters['event']);
        }

        if (isset($filters['order_id'])) {
            $query->where('order_id', (int) $filters['order_id']);
        }
    }

    /**
     * @param  Builder<PaymentNotice>  $query
     */
    private function paginatedResponse(Builder $query, array $filters): JsonResponse
    {
        $notices = $query->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->through(fn (PaymentNotice $notice) => $this->payload($notice));

        return ApiResponse::paginated($notices);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(PaymentNotice $notice): array
    {
        return [
            'id' => (int) $notice->id,
            'order_id' => (int) $notice->order_id,
            'order_number' => $notice->order_number,
            'recipient_type' => $notice->recipient_type,
            'event' => $notice->event,
            'reference' => $notice->reference,
            'amount_dong' => (int) $notice->amount_dong,
            'title' => $notice->title,
            'message' => $notice->message,
            'read_at' => $notice->read_at?->toIso8601String(),
            'is_read' => $notice->read_at !== null,
            'created_at' => $notice->created_at?->toIso8601String(),
        ];
    }
}
