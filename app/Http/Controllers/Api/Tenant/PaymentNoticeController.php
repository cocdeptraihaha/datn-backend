<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Services\Payment\BankHubService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentNoticeController extends Controller
{
    public function index(Request $request, BankHubService $bankHub): JsonResponse
    {
        $validated = $this->validateFilters($request);

        $query = PaymentNotice::query()
            ->where('recipient_type', PaymentNotice::RECIPIENT_SHOP);

        $this->applyFilters($query, $validated);

        // Order-view staff may read notices but cannot query the owner-only
        // Bank Hub endpoint. Send only the tenant's last verified link flag,
        // without calling the provider or exposing bank account details.
        $connection = $bankHub->enabled() && tenant('id') !== null ? $bankHub->connection() : null;
        $linked = $connection !== null
            && filled($connection->company_xid)
            && filled($connection->account_xid)
            && $connection->accounts_checked_at !== null
            && in_array($connection->qr_status, [
                'ready', 'bank_api_disconnected', 'virtual_account_required', 'account_type_unverified',
            ], true);

        return $this->paginatedResponse($query, $validated, ['bank_hub_linked' => $linked], true);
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
     * @param  array<string, mixed>  $meta
     */
    private function paginatedResponse(Builder $query, array $filters, array $meta = [], bool $includePaymentContent = false): JsonResponse
    {
        $notices = $query->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        // Match only shop paid notices to their exact, tenant-local confirmed
        // bank event. A refund, COD, a different event/order/amount, an
        // ambiguous duplicate or an old event without a memo is not evidence.
        $paid = $notices->getCollection()->whereStrict('event', PaymentNotice::EVENT_PAID);
        $events = $includePaymentContent && tenant('id') !== null && $paid->isNotEmpty()
            ? PaymentEvent::query()
                ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
                ->where('actor_type', 'system')
                ->where('evidence_type', 'bank_ipn')
                ->whereIn('order_id', $paid->pluck('order_id'))
                ->whereIn('evidence_reference', $paid->pluck('reference'))
                ->get(['order_id', 'evidence_reference', 'amount_dong', 'meta'])
            : collect();

        $notices->through(function (PaymentNotice $notice) use ($includePaymentContent, $events): array {
            $payload = $this->payload($notice);
            if ($includePaymentContent) {
                $matches = $notice->event === PaymentNotice::EVENT_PAID
                    ? $events->filter(fn (PaymentEvent $event): bool => (int) $event->order_id === (int) $notice->order_id
                        && $event->evidence_reference === $notice->reference
                        && (int) $event->amount_dong === (int) $notice->amount_dong)
                    : collect();
                $memo = $matches->count() === 1 ? ($matches->first()->meta['payment_content'] ?? null) : null;
                $payload['payment_content'] = is_string($memo) && trim($memo) !== '' ? $memo : null;
            }

            return $payload;
        });

        return ApiResponse::paginated($notices, $meta);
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
