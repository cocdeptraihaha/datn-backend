<?php

namespace App\Services\AfterSales;

use App\Exceptions\CheckoutException;
use App\Models\AfterSaleExchangeOrder;
use App\Models\AfterSaleRequest;
use App\Models\AfterSaleRequestItem;
use App\Models\Customer;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Models\ProductVariant;
use App\Services\Inventory\InventoryService;
use App\Services\Orders\PaymentNoticeService;
use App\Services\Tenant\DashboardCache;
use App\Support\LocalDateBounds;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AfterSaleService
{
    public function __construct(
        private readonly AfterSaleAccountingService $accounting,
        private readonly AfterSaleEligibilityService $eligibility,
        private readonly InventoryService $inventory,
        private readonly AfterSaleEvidenceService $evidence,
        private readonly AfterSaleNotificationService $notifications,
        private readonly AfterSalePresenter $presenter,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewer
     */
    public function create(Order $order, Customer $customer, array $data, array $viewer): array
    {
        try {
            $request = DB::transaction(function () use ($order, $customer, $data) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $locked->load('items.variant');

                $hash = $this->payloadHash($data);
                $existing = AfterSaleRequest::query()
                    ->where('order_id', $locked->id)
                    ->where('idempotency_key', (string) $data['idempotency_key'])
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals((string) $existing->payload_hash, $hash)) {
                        throw new CheckoutException('idempotency_key_conflict', 'Idempotency key đã được dùng cho yêu cầu khác.', [], 409);
                    }

                    return $existing;
                }

                return $this->createLocked($locked, $customer, $data, $hash);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = AfterSaleRequest::query()
                ->where('order_id', $order->id)
                ->where('idempotency_key', (string) $data['idempotency_key'])
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            if (! hash_equals((string) $existing->payload_hash, $this->payloadHash($data))) {
                throw new CheckoutException('idempotency_key_conflict', 'Idempotency key đã được dùng cho yêu cầu khác.', [], 409);
            }

            $request = $existing;
        }

        return $this->presenter->present($this->freshRequest($request->id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createLocked(Order $order, Customer $customer, array $data, string $hash): AfterSaleRequest
    {
        $eligibility = $this->eligibility->forOrder($order);
        $type = (string) $data['type'];

        if ($eligibility['blockers'] !== []) {
            $blocker = (string) $eligibility['blockers'][0];
            $reason = match ($blocker) {
                'order_not_paid' => 'order_not_paid',
                'order_not_delivered' => 'order_not_delivered',
                'delivery_time_missing' => 'delivery_time_missing',
                'return_window_expired' => 'return_window_expired',
                'cancelled_after_delivery' => 'cancelled_after_delivery',
                'order_cancelled' => 'order_cancelled',
                'no_eligible_items' => 'no_eligible_items',
                'no_refundable_amount' => 'no_refundable_amount',
                default => 'order_not_eligible',
            };
            $message = match ($reason) {
                'order_not_paid' => 'Chỉ đơn đã thanh toán mới có thể gửi yêu cầu đổi trả/hoàn tiền.',
                'order_not_delivered' => 'Chỉ đơn đã giao thành công mới có thể gửi yêu cầu đổi trả/hoàn tiền.',
                'delivery_time_missing' => 'Đơn hàng chưa có thời điểm giao thành công.',
                'return_window_expired' => 'Đã quá 7 ngày kể từ khi giao thành công.',
                'cancelled_after_delivery' => 'Đơn đã hủy sau khi giao/trả hàng không thuộc luồng hoàn tiền trước giao.',
                'no_eligible_items' => 'Không còn sản phẩm nào đủ điều kiện xử lý.',
                'no_refundable_amount' => 'Không còn số tiền thực thu có thể hoàn.',
                default => 'Đơn hàng chưa đủ điều kiện gửi yêu cầu đổi trả/hoàn tiền.',
            };

            throw new CheckoutException($reason, $message, ['blockers' => $eligibility['blockers']], 422);
        }

        if (! in_array($type, $eligibility['eligible_types'], true)) {
            throw new CheckoutException('type_not_eligible', 'Hình thức xử lý này không áp dụng cho đơn hàng.', [], 422);
        }

        $reasonCode = (string) $data['reason_code'];
        $allowedReasons = AfterSaleRequest::REASON_CODES[$type] ?? [];

        if (! in_array($reasonCode, $allowedReasons, true)) {
            throw new CheckoutException('invalid_reason', 'Lý do không hợp lệ cho hình thức xử lý đã chọn.', [], 422);
        }

        $reasonNote = trim((string) ($data['reason_note'] ?? ''));

        if ($reasonCode === 'other' && $reasonNote === '') {
            throw new CheckoutException('reason_note_required', 'Vui lòng nhập lý do chi tiết.', [], 422);
        }

        $eligibilityItems = collect($eligibility['items'])->keyBy('order_item_id');
        $orderItems = $order->items->keyBy('id');
        $lines = [];
        $seen = [];

        foreach (($data['items'] ?? []) as $rawLine) {
            $orderItemId = (int) ($rawLine['order_item_id'] ?? 0);
            $quantity = (int) ($rawLine['quantity'] ?? 0);

            if ($orderItemId <= 0 || $quantity <= 0) {
                throw new CheckoutException('invalid_after_sale_item', 'Dòng sản phẩm không hợp lệ.', [], 422);
            }

            if (isset($seen[$orderItemId])) {
                throw new CheckoutException('duplicate_item', 'Mỗi dòng đơn hàng chỉ được chọn một lần trong một yêu cầu.', [], 422);
            }
            $seen[$orderItemId] = true;

            $eligItem = $eligibilityItems->get($orderItemId);
            /** @var OrderItem|null $orderItem */
            $orderItem = $orderItems->get($orderItemId);

            if ($eligItem === null || $orderItem === null) {
                throw new CheckoutException('invalid_after_sale_item', 'Dòng sản phẩm không thuộc đơn hàng này.', [], 422);
            }

            $remaining = (int) ($eligItem['eligible_quantity'] ?? 0);

            if ($quantity > $remaining) {
                throw new CheckoutException(
                    'quantity_exceeds_eligible',
                    'Số lượng yêu cầu vượt quá số lượng còn đủ điều kiện xử lý.',
                    ['order_item_id' => $orderItemId, 'remaining' => $remaining],
                    422,
                );
            }

            $replacementVariantId = null;
            $replacementSnapshot = null;

            if ($type === AfterSaleRequest::TYPE_EXCHANGE) {
                $replacementVariantId = (int) ($rawLine['replacement_variant_id'] ?? 0);

                if ($replacementVariantId <= 0) {
                    throw new CheckoutException('invalid_replacement_variant', 'Sản phẩm đổi cần chọn phân loại thay thế.', [], 422);
                }

                $replacement = $this->assertReplacementVariant($orderItem, $replacementVariantId, $quantity);
                $replacementSnapshot = $this->replacementSnapshot($replacement);
            }

            $lines[] = [
                'order_item_id' => $orderItemId,
                'variant_id' => $orderItem->variant_id,
                'product_name' => (string) $orderItem->product_name,
                'variant_title' => $orderItem->variant_title,
                'sku' => (string) $orderItem->sku,
                'quantity' => $quantity,
                'line_paid_dong' => $this->accounting->linePaidForQuantity($orderItem, $quantity),
                'replacement_variant_id' => $replacementVariantId,
                'replacement_snapshot' => $replacementSnapshot,
            ];
        }

        if ($lines === []) {
            throw new CheckoutException('invalid_after_sale_item', 'Cần chọn ít nhất một sản phẩm để xử lý.', [], 422);
        }

        $amountMode = null;
        $requestedAmount = null;

        if (in_array($type, AfterSaleRequest::REFUND_TYPES, true)) {
            $amountMode = (string) ($data['amount_mode'] ?? '');

            if (! in_array($amountMode, ['computed', 'custom'], true)) {
                throw new CheckoutException('invalid_amount_mode', 'Cần chọn cách tính số tiền hoàn.', [], 422);
            }

            $selectedPaid = (int) collect($lines)->sum('line_paid_dong');
            $refundable = $this->accounting->refundTotals($order)['refundable_dong'];

            if ($selectedPaid <= 0 || $refundable <= 0) {
                throw new CheckoutException('no_refundable_amount', 'Không có số tiền thực thu nào có thể hoàn.', [], 422);
            }

            if ($amountMode === 'computed') {
                $requestedAmount = min($selectedPaid, $refundable);
            } else {
                $custom = (int) ($data['custom_amount_dong'] ?? 0);

                if ($custom <= 0) {
                    throw new CheckoutException('invalid_refund_amount', 'Số tiền hoàn tự nhập phải lớn hơn 0.', [], 422);
                }

                if ($custom > $selectedPaid) {
                    throw new CheckoutException(
                        'refund_amount_exceeds_selected_value',
                        'Số tiền hoàn vượt quá giá trị thực trả của các sản phẩm đã chọn.',
                        ['max_selected_dong' => $selectedPaid],
                        422,
                    );
                }

                if ($custom > $refundable) {
                    throw new CheckoutException(
                        'refund_exceeds_paid',
                        'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.',
                        ['available_dong' => $refundable],
                        422,
                    );
                }

                $requestedAmount = $custom;
            }
        }

        $shippingAddress = $type === AfterSaleRequest::TYPE_EXCHANGE ? ($data['shipping_address'] ?? null) : null;
        $bankName = trim((string) ($data['bank_name'] ?? ''));
        $bankNumber = trim((string) ($data['bank_account_number'] ?? ''));
        $bankHolder = trim((string) ($data['bank_account_holder'] ?? ''));

        if (in_array($type, AfterSaleRequest::REFUND_TYPES, true)) {
            if ($bankName === '' || $bankHolder === '' || ! preg_match('/^[0-9]{4,34}$/', $bankNumber)) {
                throw new CheckoutException('invalid_bank_account', 'Thông tin tài khoản nhận tiền không hợp lệ.', [], 422);
            }
        }

        $request = AfterSaleRequest::create([
            'request_number' => null,
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'type' => $type,
            'status' => AfterSaleRequest::STATUS_PENDING,
            'reason_code' => $reasonCode,
            'reason_note' => $reasonNote === '' ? null : $reasonNote,
            'amount_mode' => $amountMode,
            'requested_amount_dong' => $requestedAmount,
            'bank_name' => $bankName === '' ? null : $bankName,
            'bank_account_number' => $bankNumber === '' ? null : $bankNumber,
            'bank_account_holder' => $bankHolder === '' ? null : $bankHolder,
            'shipping_address' => $shippingAddress,
            'idempotency_key' => (string) $data['idempotency_key'],
            'payload_hash' => $hash,
        ]);

        $request->forceFill([
            'request_number' => 'YC-'.str_pad((string) $request->id, 5, '0', STR_PAD_LEFT),
        ])->save();

        foreach ($lines as $line) {
            $request->items()->create($line);
        }

        $this->evidence->attachToRequest($data['evidence_ids'] ?? [], $request, (int) $customer->id);

        if (in_array($type, AfterSaleRequest::REFUND_TYPES, true)) {
            $this->recordPaymentEvent(
                $order,
                'refund_requested',
                'customer',
                (int) $customer->id,
                (int) $requestedAmount,
                (string) $request->request_number,
                null,
                ['after_sale_request_id' => (int) $request->id],
            );
        }

        $this->notifications->recordEvent(
            $request,
            'created',
            null,
            AfterSaleRequest::STATUS_PENDING,
            'customer',
            (int) $customer->id,
            null,
            ['type' => $type, 'requested_amount_dong' => $requestedAmount],
        );
        $this->notifications->notify($request->setRelation('order', $order), 'created');

        return $request;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $viewer
     * @param  array{status_counts?:array<string,mixed>}  $extraMeta
     * @return array{paginator: LengthAwarePaginator, meta: array<string, mixed>}
     */
    public function paginate(array $filters, array $viewer, ?int $customerId = null): array
    {
        $base = AfterSaleRequest::query();

        if ($customerId !== null) {
            $base->where('customer_id', $customerId);
        }

        if (! empty($filters['type'])) {
            $base->where('type', (string) $filters['type']);
        }

        if (! empty($filters['order_id'])) {
            $base->where('order_id', (int) $filters['order_id']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $base->where(function ($query) use ($search): void {
                $query->whereLike('request_number', '%'.$search.'%')
                    ->orWhereHas('order', function ($orderQuery) use ($search): void {
                        $orderQuery->whereLike('order_number', '%'.$search.'%')
                            ->orWhereLike('customer_name', '%'.$search.'%');
                    });
            });
        }

        $countBase = clone $base;
        $statusCounts = ['all' => (clone $countBase)->count()];

        foreach (AfterSaleRequest::STATUS_GROUPS as $group => $statuses) {
            $statusCounts[$group] = (clone $countBase)->whereIn('status', $statuses)->count();
        }

        foreach (AfterSaleRequest::STATUSES as $status) {
            $statusCounts[$status] = (clone $countBase)->where('status', $status)->count();
        }

        $query = clone $base;

        if (! empty($filters['status_group']) && isset(AfterSaleRequest::STATUS_GROUPS[$filters['status_group']])) {
            $query->whereIn('status', AfterSaleRequest::STATUS_GROUPS[$filters['status_group']]);
        }

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $paginator = $query->with(['order', 'items', 'evidence', 'events', 'refund', 'exchangeOrder'])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (AfterSaleRequest $request): array => $this->presenter->present($request, $viewer));

        return [
            'paginator' => $paginator,
            'meta' => ['status_counts' => $statusCounts],
        ];
    }

    public function findForCustomer(int $id, Customer $customer): AfterSaleRequest
    {
        return AfterSaleRequest::query()
            ->whereKey($id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function present(AfterSaleRequest $request, array $viewer): array
    {
        return $this->presenter->present($this->freshRequest($request->id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function updateBankAccount(int $id, Customer $customer, array $data, array $viewer): array
    {
        DB::transaction(function () use ($id, $customer, $data): void {
            [, $request] = $this->lockOwned($id, $customer);

            if (! $request->isRefundType()) {
                throw new CheckoutException('invalid_after_sale_type', 'Chỉ yêu cầu có hoàn tiền mới có tài khoản nhận tiền.', [], 422);
            }

            if (! in_array($request->status, AfterSaleRequest::BANK_EDITABLE_STATUSES, true)) {
                throw new CheckoutException('bank_edit_locked', 'Không thể sửa tài khoản nhận tiền ở trạng thái này.', [], 422);
            }

            $bankName = trim((string) ($data['bank_name'] ?? ''));
            $bankNumber = trim((string) ($data['bank_account_number'] ?? ''));
            $bankHolder = trim((string) ($data['bank_account_holder'] ?? ''));

            if ($bankName === '' || $bankHolder === '' || ! preg_match('/^[0-9]{4,34}$/', $bankNumber)) {
                throw new CheckoutException('invalid_bank_account', 'Thông tin tài khoản nhận tiền không hợp lệ.', [], 422);
            }

            $from = (string) $request->status;
            $request->update([
                'bank_name' => $bankName,
                'bank_account_number' => $bankNumber,
                'bank_account_holder' => $bankHolder,
            ]);

            $this->notifications->recordEvent($request, 'bank_account_updated', $from, $from, 'customer', (int) $customer->id);
            $this->notifications->notify($request, 'bank_account_updated');
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function cancel(int $id, Customer $customer, array $viewer): array
    {
        DB::transaction(function () use ($id, $customer): void {
            [, $request] = $this->lockOwned($id, $customer);

            if (! in_array($request->status, AfterSaleRequest::CUSTOMER_CANCELLABLE_STATUSES, true)) {
                throw new CheckoutException('cancel_not_allowed', 'Chỉ có thể hủy yêu cầu đang chờ duyệt hoặc chờ gửi hàng.', [], 422);
            }

            $from = (string) $request->status;

            if ($request->hold_key !== null) {
                $this->inventory->releaseAfterSale((string) $request->hold_key);
            }

            if ($request->refund_id !== null) {
                OrderRefund::query()->whereKey($request->refund_id)->update([
                    'status' => OrderRefund::REJECTED,
                    'rejected_by' => null,
                    'rejected_at' => now(),
                    'rejection_reason' => 'Khách đã hủy yêu cầu '.$request->request_number,
                    'updated_at' => now(),
                ]);
            }

            $request->update([
                'status' => AfterSaleRequest::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'hold_key' => null,
            ]);

            $this->notifications->recordEvent($request, 'cancelled', $from, AfterSaleRequest::STATUS_CANCELLED, 'customer', (int) $customer->id);
            $this->notifications->notify($request, 'cancelled');
            DashboardCache::forgetAfterCommit();
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function updateReturnShipment(int $id, Customer $customer, array $data, array $viewer): array
    {
        DB::transaction(function () use ($id, $customer, $data): void {
            [, $request] = $this->lockOwned($id, $customer);

            if (! in_array($request->type, [AfterSaleRequest::TYPE_EXCHANGE, AfterSaleRequest::TYPE_RETURN_REFUND], true)) {
                throw new CheckoutException('invalid_after_sale_type', 'Hình thức này không cần gửi trả hàng.', [], 422);
            }

            if ($request->status !== AfterSaleRequest::STATUS_WAITING_CUSTOMER_SHIP) {
                throw new CheckoutException('shipment_not_allowed', 'Chỉ có thể cập nhật vận đơn khi yêu cầu đang chờ khách gửi hàng.', [], 422);
            }

            $carrier = trim((string) ($data['carrier'] ?? ''));
            $tracking = trim((string) ($data['tracking_number'] ?? ''));

            if ($carrier === '' || $tracking === '') {
                throw new CheckoutException('invalid_shipment', 'Cần nhập đơn vị vận chuyển và mã vận đơn.', [], 422);
            }

            $request->update([
                'status' => AfterSaleRequest::STATUS_SHIPPING_BACK,
                'return_carrier' => $carrier,
                'return_tracking_number' => $tracking,
            ]);

            $this->notifications->recordEvent(
                $request,
                'return_shipment_updated',
                AfterSaleRequest::STATUS_WAITING_CUSTOMER_SHIP,
                AfterSaleRequest::STATUS_SHIPPING_BACK,
                'customer',
                (int) $customer->id,
                null,
                ['carrier' => $carrier, 'tracking_number' => $tracking],
            );
            $this->notifications->notify($request, 'return_shipment_updated', $carrier.' - '.$tracking);
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function respondConversion(int $id, Customer $customer, bool $accept, array $viewer): array
    {
        DB::transaction(function () use ($id, $customer, $accept): void {
            [$order, $request] = $this->lockOwned($id, $customer);

            if ($request->type !== AfterSaleRequest::TYPE_EXCHANGE
                || $request->status !== AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP
                || $request->conversion_status !== 'pending') {
                throw new CheckoutException('no_pending_conversion', 'Không có đề nghị chuyển hình thức nào đang chờ phản hồi.', [], 422);
            }

            if (! $accept) {
                $request->update([
                    'conversion_status' => 'rejected',
                    'conversion_responded_at' => now(),
                ]);
                $this->notifications->recordEvent($request, 'conversion_rejected', $request->status, $request->status, 'customer', (int) $customer->id);
                $this->notifications->notify($request, 'conversion_rejected');

                return;
            }

            $amount = (int) $request->conversion_proposed_amount_dong;
            $items = $request->items()->get();
            $receivedMap = [];

            foreach ($items as $item) {
                $receivedMap[(int) $item->order_item_id] = (int) ($item->received_quantity ?? 0);
            }

            $maxReceived = $this->accounting->maxRefundForItemQuantities($order, $receivedMap);
            $available = $this->accounting->availableRefundDong($order, $request->id);

            if ($amount > $maxReceived) {
                throw new CheckoutException('refund_amount_exceeds_selected_value', 'Số tiền hoàn vượt quá giá trị hàng thực nhận.', ['max_selected_dong' => $maxReceived], 422);
            }

            if ($amount > $available) {
                throw new CheckoutException('refund_exceeds_paid', 'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.', ['available_dong' => $available], 422);
            }

            if ($request->hold_key !== null) {
                $this->inventory->releaseAfterSale((string) $request->hold_key);
            }

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'return_id' => null,
                'amount_dong' => $amount,
                'reason' => 'Chuyển từ đổi hàng '.$request->request_number,
                'status' => OrderRefund::APPROVED,
                'is_sandbox' => $this->accounting->isSandbox($order),
                'requested_by' => $request->conversion_proposed_by,
                'approved_by' => $request->conversion_proposed_by,
                'approved_at' => now(),
                'after_sale_request_id' => $request->id,
            ]);

            $this->recordPaymentEvent(
                $order,
                'refund_approved',
                'user',
                (int) $request->conversion_proposed_by,
                $amount,
                (string) $request->request_number,
                null,
                ['after_sale_request_id' => (int) $request->id, 'refund_id' => (int) $refund->id, 'converted_from' => 'exchange'],
            );

            $oldReason = (string) $request->reason_code;
            $newReason = in_array($oldReason, AfterSaleRequest::REASON_CODES[AfterSaleRequest::TYPE_RETURN_REFUND], true)
                ? $oldReason
                : 'other';
            $reasonNote = $request->reason_note;

            if ($newReason === 'other' && blank($reasonNote)) {
                $reasonNote = 'Chuyển đổi từ yêu cầu đổi hàng '.$request->request_number;
            }

            $request->update([
                'type' => AfterSaleRequest::TYPE_RETURN_REFUND,
                'status' => AfterSaleRequest::STATUS_WAITING_REFUND,
                'reason_code' => $newReason,
                'reason_note' => $reasonNote,
                'approved_amount_dong' => $amount,
                'refund_id' => $refund->id,
                'conversion_status' => 'accepted',
                'conversion_responded_at' => now(),
                'hold_key' => null,
            ]);

            $this->notifications->recordEvent($request, 'conversion_accepted', AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP, AfterSaleRequest::STATUS_WAITING_REFUND, 'customer', (int) $customer->id);
            $this->notifications->recordEvent($request, 'waiting_refund', AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP, AfterSaleRequest::STATUS_WAITING_REFUND, 'customer', (int) $customer->id);
            $this->notifications->notify($request, 'waiting_refund');
            DashboardCache::forgetAfterCommit();
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function decide(int $id, int $actorId, string $role, array $permissions, string $decision, ?string $note, array $viewer): array
    {
        DB::transaction(function () use ($id, $actorId, $role, $decision, $note): void {
            [$order, $request] = $this->lockContext($id);

            if ($request->status !== AfterSaleRequest::STATUS_PENDING) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ yêu cầu đang chờ duyệt mới có thể xử lý.', [], 422);
            }

            if ($request->isRefundType() && $role !== 'owner') {
                throw new CheckoutException('owner_only', 'Chỉ chủ cửa hàng được duyệt hoặc từ chối yêu cầu hoàn tiền.', [], 403);
            }

            if ($decision === 'reject') {
                $trimmed = trim((string) $note);

                if ($trimmed === '') {
                    throw new CheckoutException('rejection_reason_required', 'Cần nhập lý do từ chối.', [], 422);
                }

                $request->update([
                    'status' => AfterSaleRequest::STATUS_REJECTED,
                    'decided_by' => $actorId,
                    'decided_at' => now(),
                    'decision_note' => $trimmed,
                    'rejection_reason' => $trimmed,
                ]);
                $this->notifications->recordEvent($request, 'rejected', AfterSaleRequest::STATUS_PENDING, AfterSaleRequest::STATUS_REJECTED, 'user', $actorId, $trimmed);
                $this->notifications->notify($request, 'rejected', $trimmed);

                return;
            }

            $items = $request->items()->get();
            $eligible = $this->accounting->eligibleQuantities($order, $request->id);

            foreach ($items as $item) {
                $remaining = (int) ($eligible[(int) $item->order_item_id]['eligible'] ?? 0);

                if ((int) $item->quantity > $remaining) {
                    throw new CheckoutException(
                        'quantity_exceeds_eligible',
                        'Số lượng yêu cầu vượt quá số lượng còn đủ điều kiện xử lý.',
                        ['order_item_id' => (int) $item->order_item_id, 'remaining' => $remaining],
                        422,
                    );
                }
            }

            $approvedAmount = null;
            $holdKey = null;
            $refundId = null;

            if ($request->type === AfterSaleRequest::TYPE_EXCHANGE) {
                $groups = [];

                foreach ($items as $item) {
                    $variantId = (int) $item->replacement_variant_id;
                    $this->assertReplacementVariant($order->items->keyBy('id')->get((int) $item->order_item_id), $variantId, (int) $item->quantity);
                    $groups[$variantId] = ($groups[$variantId] ?? 0) + (int) $item->quantity;
                }

                $holdKey = 'as:'.substr(hash('sha256', (string) (tenant('id') ?? 'central').':'.$request->id), 0, 40);

                try {
                    foreach ($groups as $variantId => $quantity) {
                        $this->inventory->reserveAfterSale((int) $variantId, (int) $quantity, $holdKey);
                    }
                } catch (\RuntimeException $exception) {
                    if (in_array($exception->getMessage(), ['INSUFFICIENT_AVAILABLE', 'ALREADY_RESERVED'], true)) {
                        throw new CheckoutException('replacement_out_of_stock', 'Không còn đủ tồn kho sản phẩm thay thế.', [], 422);
                    }

                    throw $exception;
                }
            } else {
                $quantities = [];

                foreach ($items as $item) {
                    $quantities[(int) $item->order_item_id] = (int) $item->quantity;
                }

                $selectedMax = $this->accounting->maxRefundForItemQuantities($order, $quantities);
                $available = $this->accounting->availableRefundDong($order, $request->id);
                $requested = (int) $request->requested_amount_dong;

                if ($requested <= 0) {
                    throw new CheckoutException('no_refundable_amount', 'Không có số tiền thực thu nào có thể hoàn.', [], 422);
                }

                if ($requested > $selectedMax) {
                    throw new CheckoutException(
                        'refund_amount_exceeds_selected_value',
                        'Số tiền hoàn vượt quá giá trị thực trả của các sản phẩm đã chọn.',
                        ['max_selected_dong' => $selectedMax],
                        422,
                    );
                }

                if ($requested > $available) {
                    throw new CheckoutException(
                        'refund_exceeds_paid',
                        'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.',
                        ['available_dong' => $available],
                        422,
                    );
                }

                $approvedAmount = $requested;
                $reason = 'Yêu cầu '.$request->request_number.' - '.$request->reason_code
                    .($request->reason_note ? ': '.$request->reason_note : '');
                $refund = OrderRefund::create([
                    'order_id' => $order->id,
                    'return_id' => null,
                    'amount_dong' => $approvedAmount,
                    'reason' => $reason,
                    'status' => OrderRefund::APPROVED,
                    'is_sandbox' => $this->accounting->isSandbox($order),
                    'requested_by' => $actorId,
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'after_sale_request_id' => $request->id,
                ]);
                $refundId = $refund->id;

                $this->recordPaymentEvent(
                    $order,
                    'refund_approved',
                    'user',
                    $actorId,
                    $approvedAmount,
                    (string) $request->request_number,
                    null,
                    ['after_sale_request_id' => (int) $request->id, 'refund_id' => (int) $refund->id],
                );
            }

            $next = $request->type === AfterSaleRequest::TYPE_REFUND_ONLY
                ? AfterSaleRequest::STATUS_WAITING_REFUND
                : AfterSaleRequest::STATUS_WAITING_CUSTOMER_SHIP;

            $request->update([
                'status' => $next,
                'approved_amount_dong' => $approvedAmount,
                'refund_id' => $refundId,
                'hold_key' => $holdKey,
                'return_address' => $request->type === AfterSaleRequest::TYPE_REFUND_ONLY ? null : $this->returnAddressSnapshot(),
                'decided_by' => $actorId,
                'decided_at' => now(),
                'decision_note' => $note === null || trim($note) === '' ? null : trim($note),
            ]);

            $this->notifications->recordEvent($request, 'accepted', AfterSaleRequest::STATUS_PENDING, $next, 'user', $actorId, $note);
            $this->notifications->notify($request, 'approved');

            if ($request->type === AfterSaleRequest::TYPE_REFUND_ONLY) {
                $this->notifications->recordEvent($request, 'waiting_refund', AfterSaleRequest::STATUS_PENDING, $next, 'user', $actorId);
                $this->notifications->notify($request, 'waiting_refund');
            }
            DashboardCache::forgetAfterCommit();
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function markReceived(int $id, int $actorId, array $permissions, array $viewer): array
    {
        DB::transaction(function () use ($id, $actorId, $permissions): void {
            $this->assertPermission($permissions, 'returns.process');
            [, $request] = $this->lockContext($id);

            if (! in_array($request->type, [AfterSaleRequest::TYPE_EXCHANGE, AfterSaleRequest::TYPE_RETURN_REFUND], true)) {
                throw new CheckoutException('inspection_not_allowed', 'Yêu cầu này không cần nhận hàng trả.', [], 422);
            }

            if ($request->status !== AfterSaleRequest::STATUS_SHIPPING_BACK) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ xác nhận nhận hàng khi khách đang gửi trả hàng.', [], 422);
            }

            $request->update(['status' => AfterSaleRequest::STATUS_WAITING_INSPECTION]);
            $this->notifications->recordEvent($request, 'goods_received', AfterSaleRequest::STATUS_SHIPPING_BACK, AfterSaleRequest::STATUS_WAITING_INSPECTION, 'user', $actorId);
            $this->notifications->notify($request, 'goods_received');
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<int, string>  $permissions
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function inspect(int $id, int $actorId, array $permissions, array $lines, ?string $note, array $viewer): array
    {
        DB::transaction(function () use ($id, $actorId, $permissions, $lines, $note): void {
            $this->assertPermission($permissions, 'returns.process');
            [$order, $request] = $this->lockContext($id);

            if (! in_array($request->type, [AfterSaleRequest::TYPE_EXCHANGE, AfterSaleRequest::TYPE_RETURN_REFUND], true)) {
                throw new CheckoutException('inspection_not_allowed', 'Yêu cầu này không cần kiểm hàng trả.', [], 422);
            }

            if (! in_array($request->status, [AfterSaleRequest::STATUS_SHIPPING_BACK, AfterSaleRequest::STATUS_WAITING_INSPECTION], true)) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ kiểm hàng khi hàng đang trả về hoặc chờ kiểm hàng.', [], 422);
            }

            $items = $request->items()->get()->keyBy('order_item_id');
            $lineMap = [];

            foreach ($lines as $line) {
                $itemId = (int) ($line['order_item_id'] ?? 0);

                if ($itemId <= 0 || isset($lineMap[$itemId]) || ! $items->has($itemId)) {
                    throw new CheckoutException('inspection_lines_mismatch', 'Danh sách kiểm hàng phải khớp đúng các dòng sản phẩm của yêu cầu.', [], 422);
                }

                $lineMap[$itemId] = [
                    'received_quantity' => (int) ($line['received_quantity'] ?? -1),
                    'restock' => filter_var($line['restock'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
            }

            if (count($lineMap) !== $items->count()) {
                throw new CheckoutException('inspection_lines_mismatch', 'Danh sách kiểm hàng phải khớp đúng các dòng sản phẩm của yêu cầu.', [], 422);
            }

            $discrepancy = false;
            $receivedMap = [];

            foreach ($items as $item) {
                $line = $lineMap[(int) $item->order_item_id];

                if ($line['received_quantity'] < 0 || $line['received_quantity'] > (int) $item->quantity) {
                    throw new CheckoutException('inspection_lines_mismatch', 'Số lượng thực nhận không hợp lệ.', [], 422);
                }

                if ($line['restock'] && $line['received_quantity'] > 0) {
                    $this->assertPermission($permissions, 'returns.restock');
                }

                if ($line['received_quantity'] !== (int) $item->quantity
                    || ($line['received_quantity'] > 0 && ! $line['restock'])) {
                    $discrepancy = true;
                }

                $receivedMap[(int) $item->order_item_id] = $line['received_quantity'];
            }

            $inspectionNote = trim((string) ($note ?? ''));

            if ($discrepancy && $inspectionNote === '') {
                throw new CheckoutException('inspection_note_required', 'Cần ghi nhận chênh lệch hoặc tình trạng hàng khi thực nhận khác yêu cầu.', [], 422);
            }

            $from = (string) $request->status;
            $approvedAmount = $request->approved_amount_dong;

            if ($request->type === AfterSaleRequest::TYPE_RETURN_REFUND) {
                $totalReceived = array_sum($receivedMap);

                if ($totalReceived <= 0) {
                    throw new CheckoutException('no_received_items', 'Chưa nhận được sản phẩm nào để hoàn tiền.', [], 422);
                }

                $maxReceived = $this->accounting->maxRefundForItemQuantities($order, $receivedMap);
                $available = $this->accounting->availableRefundDong($order, $request->id);
                $cap = min($maxReceived, $available);
                $approved = min((int) $request->approved_amount_dong, $cap);

                if ($approved <= 0) {
                    throw new CheckoutException('no_refundable_amount', 'Không còn số tiền thực thu có thể hoàn.', [], 422);
                }

                $approvedAmount = $approved;

                if ((int) $request->approved_amount_dong !== $approved) {
                    $request->approved_amount_dong = $approved;
                }

                if ($request->refund_id !== null) {
                    $voucher = OrderRefund::query()->lockForUpdate()->find($request->refund_id);

                    if ($voucher !== null && $voucher->status === OrderRefund::APPROVED) {
                        $voucher->update(['amount_dong' => $approved]);
                    }
                }
            }

            foreach ($items as $item) {
                $line = $lineMap[(int) $item->order_item_id];
                $restocked = 0;

                if ($line['restock'] && $line['received_quantity'] > 0) {
                    $variantId = (int) ($item->variant_id ?? 0);

                    if ($variantId <= 0 || ! ProductVariant::query()->whereKey($variantId)->exists()) {
                        throw new CheckoutException('invalid_return_variant', 'Dòng sản phẩm không có biến thể hợp lệ để nhập kho.', [], 422);
                    }

                    $this->inventory->restockForAfterSale($variantId, $line['received_quantity'], (int) $request->id, $actorId);
                    $restocked = $line['received_quantity'];
                }

                $item->update([
                    'received_quantity' => $line['received_quantity'],
                    'restock' => $line['restock'],
                    'restocked_quantity' => $restocked,
                ]);
            }

            $next = $request->type === AfterSaleRequest::TYPE_EXCHANGE
                ? AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP
                : AfterSaleRequest::STATUS_WAITING_REFUND;

            $request->fill([
                'status' => $next,
                'inspection_note' => $inspectionNote === '' ? null : $inspectionNote,
                'inspected_by' => $actorId,
                'inspected_at' => now(),
                'approved_amount_dong' => $approvedAmount,
            ])->save();

            if ($from === AfterSaleRequest::STATUS_SHIPPING_BACK) {
                $this->notifications->recordEvent($request, 'goods_received', $from, $from, 'user', $actorId);
                $this->notifications->notify($request, 'goods_received');
            }

            $this->notifications->recordEvent($request, 'inspection_completed', $from, $next, 'user', $actorId, $inspectionNote === '' ? null : $inspectionNote);

            if ($request->type === AfterSaleRequest::TYPE_RETURN_REFUND) {
                $this->notifications->recordEvent($request, 'waiting_refund', $from, $next, 'user', $actorId);
                $this->notifications->notify($request, 'waiting_refund');
            }
            DashboardCache::forgetAfterCommit();
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function proposeConversion(int $id, int $actorId, string $role, int $amount, ?string $note, array $viewer): array
    {
        $this->assertOwner($role);

        DB::transaction(function () use ($id, $actorId, $amount, $note): void {
            [$order, $request] = $this->lockContext($id);

            if ($request->type !== AfterSaleRequest::TYPE_EXCHANGE
                || $request->status !== AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP) {
                throw new CheckoutException('conversion_not_allowed', 'Chỉ đề nghị chuyển hình thức sau khi đã nhận hàng đổi và đang chờ gửi hàng thay thế.', [], 422);
            }

            if ($request->conversion_status === 'pending') {
                throw new CheckoutException('conversion_pending', 'Đang có đề nghị chuyển hình thức chờ khách phản hồi.', [], 409);
            }

            if ($amount <= 0) {
                throw new CheckoutException('invalid_refund_amount', 'Số tiền hoàn phải lớn hơn 0.', [], 422);
            }

            $receivedMap = [];
            foreach ($request->items()->get() as $item) {
                $receivedMap[(int) $item->order_item_id] = (int) ($item->received_quantity ?? 0);
            }

            $maxReceived = $this->accounting->maxRefundForItemQuantities($order, $receivedMap);
            $available = $this->accounting->availableRefundDong($order, $request->id);

            if ($amount > $maxReceived) {
                throw new CheckoutException('refund_amount_exceeds_selected_value', 'Số tiền hoàn vượt quá giá trị hàng thực nhận.', ['max_selected_dong' => $maxReceived], 422);
            }

            if ($amount > $available) {
                throw new CheckoutException('refund_exceeds_paid', 'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.', ['available_dong' => $available], 422);
            }

            $request->update([
                'conversion_status' => 'pending',
                'conversion_proposed_amount_dong' => $amount,
                'conversion_note' => $note === null || trim($note) === '' ? null : trim($note),
                'conversion_proposed_by' => $actorId,
                'conversion_proposed_at' => now(),
                'conversion_responded_at' => null,
            ]);

            $this->notifications->recordEvent($request, 'conversion_proposed', $request->status, $request->status, 'user', $actorId, $request->conversion_note);
            $this->notifications->notify($request, 'conversion_proposed', $request->conversion_note);
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function shipReplacement(int $id, int $actorId, string $carrier, string $tracking, array $permissions, array $viewer): array
    {
        DB::transaction(function () use ($id, $actorId, $carrier, $tracking, $permissions): void {
            $this->assertPermission($permissions, 'returns.process');
            [$order, $request] = $this->lockContext($id);

            if ($request->type !== AfterSaleRequest::TYPE_EXCHANGE || $request->status !== AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ gửi hàng thay thế khi yêu cầu đổi hàng đang chờ gửi hàng thay thế.', [], 422);
            }

            if ($request->conversion_status === 'pending') {
                throw new CheckoutException('conversion_pending', 'Khách đang phản hồi đề nghị chuyển hình thức xử lý.', [], 409);
            }

            $holdKey = (string) ($request->hold_key ?? '');

            if ($holdKey === '') {
                throw new CheckoutException('inventory_hold_missing', 'Không tìm thấy tồn kho sản phẩm thay thế đã giữ.', [], 422);
            }

            $reserved = (int) InventoryReservation::query()
                ->where('checkout_id', $holdKey)
                ->where('status', 'reserved')
                ->sum('quantity');
            $expected = (int) $request->items()->sum('quantity');

            if ($reserved !== $expected || $reserved <= 0) {
                throw new CheckoutException('inventory_hold_missing', 'Tồn kho sản phẩm thay thế đã giữ không còn khớp yêu cầu.', [], 422);
            }

            try {
                $this->inventory->commitAfterSale($holdKey, (int) $request->id);
            } catch (\RuntimeException $exception) {
                if ($exception->getMessage() === 'RESERVATION_MISSING') {
                    throw new CheckoutException('inventory_hold_missing', 'Không tìm thấy tồn kho sản phẩm thay thế đã giữ.', [], 422);
                }

                throw $exception;
            }

            $items = $request->items()->get();
            $snapshot = $items->map(fn (AfterSaleRequestItem $item): array => [
                'order_item_id' => (int) $item->order_item_id,
                'original_variant_id' => $item->variant_id,
                'replacement_variant_id' => $item->replacement_variant_id,
                'quantity' => (int) $item->quantity,
                'product_name' => (string) $item->product_name,
                'sku' => (string) $item->sku,
                'replacement' => $item->replacement_snapshot,
            ])->all();

            $exchange = AfterSaleExchangeOrder::create([
                'exchange_number' => null,
                'after_sale_request_id' => $request->id,
                'original_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'customer_name' => (string) $order->customer_name,
                'customer_phone' => (string) $order->customer_phone,
                'customer_email' => $order->customer_email,
                'shipping_address' => $request->shipping_address ?? $order->shipping_address ?? [],
                'items' => $snapshot,
                'carrier' => $carrier,
                'tracking_number' => $tracking,
                'status' => 'shipped',
                'shipped_at' => now(),
                'created_by' => $actorId,
            ]);
            $exchange->forceFill([
                'exchange_number' => 'DX-'.str_pad((string) $exchange->id, 5, '0', STR_PAD_LEFT),
            ])->save();

            $request->update([
                'status' => AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING,
                'replacement_carrier' => $carrier,
                'replacement_tracking_number' => $tracking,
                'hold_key' => null,
            ]);

            $this->notifications->recordEvent(
                $request,
                'replacement_shipped',
                AfterSaleRequest::STATUS_WAITING_REPLACEMENT_SHIP,
                AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING,
                'user',
                $actorId,
                null,
                ['carrier' => $carrier, 'tracking_number' => $tracking, 'exchange_number' => $exchange->exchange_number],
            );
            $this->notifications->notify($request, 'replacement_shipped', $carrier.' - '.$tracking);
            DashboardCache::forgetAfterCommit();
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function confirmReplacementDelivered(int $id, int $actorId, array $permissions, array $viewer): array
    {
        DB::transaction(function () use ($id, $actorId, $permissions): void {
            $this->assertPermission($permissions, 'returns.process');
            [, $request] = $this->lockContext($id);

            if ($request->type !== AfterSaleRequest::TYPE_EXCHANGE || $request->status !== AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ xác nhận giao xong khi hàng thay thế đang giao.', [], 422);
            }

            $exchange = AfterSaleExchangeOrder::query()->where('after_sale_request_id', $request->id)->first();

            if ($exchange === null) {
                throw new CheckoutException('exchange_order_missing', 'Không tìm thấy đơn đổi hàng liên kết.', [], 422);
            }

            $exchange->update(['status' => 'delivered', 'delivered_at' => now()]);
            $request->update(['status' => AfterSaleRequest::STATUS_COMPLETED, 'completed_at' => now()]);

            $this->notifications->recordEvent($request, 'replacement_delivered', AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING, AfterSaleRequest::STATUS_COMPLETED, 'user', $actorId);
            $this->notifications->recordEvent($request, 'completed', AfterSaleRequest::STATUS_REPLACEMENT_SHIPPING, AfterSaleRequest::STATUS_COMPLETED, 'user', $actorId);
            $this->notifications->notify($request, 'completed');
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function adjustRefundAmount(int $id, int $actorId, string $role, int $amount, ?string $note, array $viewer): array
    {
        $this->assertOwner($role);

        DB::transaction(function () use ($id, $actorId, $amount, $note): void {
            [$order, $request] = $this->lockContext($id);

            if (! $request->isRefundType()) {
                throw new CheckoutException('invalid_after_sale_type', 'Yêu cầu này không có hoàn tiền.', [], 422);
            }

            if ($request->status !== AfterSaleRequest::STATUS_WAITING_REFUND) {
                throw new CheckoutException('refund_amount_locked', 'Chỉ điều chỉnh số tiền hoàn khi đang chờ hoàn tiền.', [], 422);
            }

            if ($amount <= 0) {
                throw new CheckoutException('invalid_refund_amount', 'Số tiền hoàn phải lớn hơn 0.', [], 422);
            }

            $quantities = $this->refundQuantityMap($request);
            $maxSelected = $this->accounting->maxRefundForItemQuantities($order, $quantities);
            $available = $this->accounting->availableRefundDong($order, $request->id);

            if ($amount > $maxSelected) {
                throw new CheckoutException('refund_amount_exceeds_selected_value', 'Số tiền hoàn vượt quá giá trị sản phẩm đã chọn.', ['max_selected_dong' => $maxSelected], 422);
            }

            if ($amount > $available) {
                throw new CheckoutException('refund_exceeds_paid', 'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.', ['available_dong' => $available], 422);
            }

            $request->update(['approved_amount_dong' => $amount]);

            if ($request->refund_id !== null) {
                $voucher = OrderRefund::query()->lockForUpdate()->find($request->refund_id);

                if ($voucher !== null && $voucher->status === OrderRefund::APPROVED) {
                    $voucher->update(['amount_dong' => $amount]);
                }
            }

            $this->notifications->recordEvent(
                $request,
                'refund_amount_adjusted',
                AfterSaleRequest::STATUS_WAITING_REFUND,
                AfterSaleRequest::STATUS_WAITING_REFUND,
                'user',
                $actorId,
                $note === null || trim($note) === '' ? null : trim($note),
                ['approved_amount_dong' => $amount],
            );
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function startRefund(int $id, int $actorId, string $role, array $viewer): array
    {
        $this->assertOwner($role);

        DB::transaction(function () use ($id, $actorId): void {
            [$order, $request] = $this->lockContext($id);

            if (! $request->isRefundType() || $request->status !== AfterSaleRequest::STATUS_WAITING_REFUND) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ bắt đầu hoàn tiền khi yêu cầu đang chờ hoàn tiền.', [], 422);
            }

            if (blank($request->bank_name) || blank($request->bank_account_number) || blank($request->bank_account_holder)) {
                throw new CheckoutException('bank_account_missing', 'Yêu cầu chưa có đầy đủ thông tin tài khoản nhận tiền.', [], 422);
            }

            $voucher = $request->refund_id === null
                ? null
                : OrderRefund::query()->lockForUpdate()->find($request->refund_id);

            if ($voucher === null) {
                throw new CheckoutException('refund_voucher_missing', 'Không tìm thấy phiếu hoàn tiền liên kết.', [], 422);
            }

            if ($voucher->status !== OrderRefund::APPROVED) {
                throw new CheckoutException('invalid_refund_state', 'Phiếu hoàn tiền không ở trạng thái chờ chuyển khoản.', [], 422);
            }

            $amount = (int) $request->approved_amount_dong;

            if ($amount <= 0) {
                throw new CheckoutException('no_refundable_amount', 'Số tiền hoàn phải lớn hơn 0.', [], 422);
            }

            $maxSelected = $this->accounting->maxRefundForItemQuantities($order, $this->refundQuantityMap($request));
            $available = $this->accounting->availableRefundDong($order, $request->id);

            if ($amount > $maxSelected) {
                throw new CheckoutException('refund_amount_exceeds_selected_value', 'Số tiền hoàn vượt quá giá trị sản phẩm đã chọn.', ['max_selected_dong' => $maxSelected], 422);
            }

            if ($amount > $available) {
                throw new CheckoutException('refund_exceeds_paid', 'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.', ['available_dong' => $available], 422);
            }

            if ((int) $voucher->amount_dong !== $amount) {
                $voucher->update(['amount_dong' => $amount]);
            }

            $request->update(['status' => AfterSaleRequest::STATUS_TRANSFERRING, 'reconciliation_required' => false]);

            $this->notifications->recordEvent($request, 'refund_started', AfterSaleRequest::STATUS_WAITING_REFUND, AfterSaleRequest::STATUS_TRANSFERRING, 'user', $actorId);
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function confirmRefund(int $id, int $actorId, string $role, array $data, array $viewer, bool $allowReconciliation = false): array
    {
        $this->assertOwner($role);

        $code = trim((string) ($data['bank_transaction_code'] ?? ''));
        $receiptId = (int) ($data['transfer_receipt_evidence_id'] ?? 0);
        $note = trim((string) ($data['note'] ?? ''));
        $confirmed = filter_var($data['confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($code === '') {
            throw new CheckoutException('invalid_reference', 'Mã giao dịch ngân hàng là bắt buộc.', [], 422);
        }

        if ($receiptId <= 0) {
            throw new CheckoutException('invalid_transfer_receipt', 'Cần đính kèm chứng từ chuyển khoản.', [], 422);
        }

        if (! $confirmed) {
            throw new CheckoutException('confirmation_required', 'Cần xác nhận đã chuyển đúng số tiền cho khách hàng.', [], 422);
        }

        try {
            DB::transaction(function () use ($id, $actorId, $code, $receiptId, $note, $allowReconciliation): void {
                [$order, $request] = $this->lockContext($id);

                if (! $request->isRefundType() || $request->status !== AfterSaleRequest::STATUS_TRANSFERRING) {
                    throw new CheckoutException('invalid_after_sale_state', 'Chỉ xác nhận hoàn tiền khi yêu cầu đang chuyển tiền.', [], 422);
                }

                if ($allowReconciliation && ! $request->reconciliation_required) {
                    throw new CheckoutException('reconciliation_not_required', 'Yêu cầu không cần đối soát.', [], 422);
                }

                if (! $allowReconciliation && $request->reconciliation_required) {
                    throw new CheckoutException('reconciliation_required', 'Cần đối soát kết quả chuyển khoản trước khi xác nhận.', [], 422);
                }

                $voucher = $request->refund_id === null
                    ? null
                    : OrderRefund::query()->lockForUpdate()->find($request->refund_id);

                if ($voucher === null) {
                    throw new CheckoutException('refund_voucher_missing', 'Không tìm thấy phiếu hoàn tiền liên kết.', [], 422);
                }

                if ($voucher->status !== OrderRefund::APPROVED) {
                    throw new CheckoutException('invalid_refund_state', 'Phiếu hoàn tiền không ở trạng thái có thể xác nhận.', [], 422);
                }

                $amount = (int) $request->approved_amount_dong;

                if ($amount <= 0) {
                    throw new CheckoutException('no_refundable_amount', 'Số tiền hoàn phải lớn hơn 0.', [], 422);
                }

                $maxSelected = $this->accounting->maxRefundForItemQuantities($order, $this->refundQuantityMap($request));
                $available = $this->accounting->availableRefundDong($order, $request->id);

                if ($amount > $maxSelected) {
                    throw new CheckoutException('refund_amount_exceeds_selected_value', 'Số tiền hoàn vượt quá giá trị sản phẩm đã chọn.', ['max_selected_dong' => $maxSelected], 422);
                }

                if ($amount > $available) {
                    throw new CheckoutException('refund_exceeds_paid', 'Số tiền hoàn vượt quá số tiền đã thu còn có thể hoàn.', ['available_dong' => $available], 422);
                }

                $duplicate = OrderRefund::query()
                    ->where('reference', $code)
                    ->where('id', '!=', $voucher->id)
                    ->exists();

                if ($duplicate) {
                    throw new CheckoutException('duplicate_reference', 'Mã giao dịch ngân hàng đã được sử dụng.', [], 409);
                }

                $receipt = $this->evidence->attachReceipt($receiptId, $request);

                try {
                    $voucher->update([
                        'status' => OrderRefund::CONFIRMED,
                        'amount_dong' => $amount,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => now(),
                        'reference' => $code,
                        'proof_note' => $note === '' ? null : $note,
                        'transfer_receipt_evidence_id' => $receipt->id,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw new CheckoutException('duplicate_reference', 'Mã giao dịch ngân hàng đã được sử dụng.', [], 409);
                }

                $confirmedTotal = (int) OrderRefund::query()
                    ->where('order_id', $order->id)
                    ->where('status', OrderRefund::CONFIRMED)
                    ->sum('amount_dong');
                $paid = $this->accounting->paidDong($order);
                $newFinancial = $paid > 0 && $confirmedTotal >= $paid ? 'refunded' : 'partially_refunded';

                if ((string) $order->financial_status !== $newFinancial) {
                    $order->forceFill(['financial_status' => $newFinancial])->save();
                }

                $request->update([
                    'status' => AfterSaleRequest::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'reconciliation_required' => false,
                    'reconciliation_note' => null,
                ]);

                $this->recordPaymentEvent(
                    $order,
                    'refund_confirmed',
                    'user',
                    $actorId,
                    $amount,
                    $code,
                    $note === '' ? null : $note,
                    ['after_sale_request_id' => (int) $request->id, 'refund_id' => (int) $voucher->id],
                );

                $this->notifications->recordEvent(
                    $request,
                    'refund_confirmed',
                    AfterSaleRequest::STATUS_TRANSFERRING,
                    AfterSaleRequest::STATUS_COMPLETED,
                    'user',
                    $actorId,
                    null,
                    ['refund_id' => $voucher->id, 'amount_dong' => $amount],
                );
                $this->notifications->recordEvent(
                    $request,
                    'completed',
                    AfterSaleRequest::STATUS_TRANSFERRING,
                    AfterSaleRequest::STATUS_COMPLETED,
                    'user',
                    $actorId,
                );
                $this->notifications->notify($request, 'refund_confirmed');
                $this->notifications->notify($request, 'completed');

                app(PaymentNoticeService::class)->notify($order->fresh(), 'refunded', (string) $voucher->id);
                DashboardCache::forgetAfterCommit();
            }, 5);
        } catch (UniqueConstraintViolationException) {
            throw new CheckoutException('duplicate_reference', 'Mã giao dịch ngân hàng đã được sử dụng.', [], 409);
        }

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function reportRefundFailure(int $id, int $actorId, string $role, string $outcome, string $reason, array $viewer): array
    {
        $this->assertOwner($role);

        if (! in_array($outcome, ['failed', 'unknown'], true)) {
            throw new CheckoutException('invalid_refund_outcome', 'Kết quả chuyển khoản không hợp lệ.', [], 422);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new CheckoutException('failure_reason_required', 'Cần nhập lý do chuyển khoản thất bại hoặc chưa xác định.', [], 422);
        }

        DB::transaction(function () use ($id, $actorId, $outcome, $reason): void {
            [, $request] = $this->lockContext($id);

            if (! $request->isRefundType() || $request->status !== AfterSaleRequest::STATUS_TRANSFERRING) {
                throw new CheckoutException('invalid_after_sale_state', 'Chỉ báo lỗi chuyển khoản khi yêu cầu đang chuyển tiền.', [], 422);
            }

            if ($request->reconciliation_required) {
                throw new CheckoutException('reconciliation_required', 'Yêu cầu đang chờ đối soát; hãy xử lý bằng thao tác đối soát.', [], 422);
            }

            if ($outcome === 'failed') {
                $request->update([
                    'status' => AfterSaleRequest::STATUS_WAITING_REFUND,
                    'reconciliation_required' => false,
                    'reconciliation_note' => null,
                ]);
                $this->notifications->recordEvent($request, 'refund_failed', AfterSaleRequest::STATUS_TRANSFERRING, AfterSaleRequest::STATUS_WAITING_REFUND, 'user', $actorId, $reason);

                return;
            }

            $request->update([
                'reconciliation_required' => true,
                'reconciliation_note' => $reason,
            ]);
            $this->notifications->recordEvent($request, 'refund_reconciliation_required', AfterSaleRequest::STATUS_TRANSFERRING, AfterSaleRequest::STATUS_TRANSFERRING, 'user', $actorId, $reason);
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewer
     * @return array<string, mixed>
     */
    public function reconcileRefund(int $id, int $actorId, string $role, array $data, array $viewer): array
    {
        $this->assertOwner($role);

        $outcome = (string) ($data['outcome'] ?? '');

        if (! in_array($outcome, ['failed', 'succeeded'], true)) {
            throw new CheckoutException('invalid_refund_outcome', 'Kết quả đối soát không hợp lệ.', [], 422);
        }

        if ($outcome === 'succeeded') {
            return $this->confirmRefund($id, $actorId, $role, $data, $viewer, true);
        }

        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw new CheckoutException('failure_reason_required', 'Cần nhập lý do đối soát.', [], 422);
        }

        DB::transaction(function () use ($id, $actorId, $reason): void {
            [, $request] = $this->lockContext($id);

            if (! $request->isRefundType() || $request->status !== AfterSaleRequest::STATUS_TRANSFERRING || ! $request->reconciliation_required) {
                throw new CheckoutException('reconciliation_not_required', 'Yêu cầu không ở trạng thái cần đối soát.', [], 422);
            }

            $request->update([
                'status' => AfterSaleRequest::STATUS_WAITING_REFUND,
                'reconciliation_required' => false,
                'reconciliation_note' => null,
            ]);
            $this->notifications->recordEvent($request, 'refund_reconciled_failed', AfterSaleRequest::STATUS_TRANSFERRING, AfterSaleRequest::STATUS_WAITING_REFUND, 'user', $actorId, $reason);
        }, 5);

        return $this->presenter->present($this->freshRequest($id), $viewer);
    }

    /**
     * @param  array{from?:string|null, to?:string|null}  $filters
     * @return array<string, mixed>
     */
    public function report(array $filters): array
    {
        $from = isset($filters['from']) && $filters['from'] !== null && $filters['from'] !== ''
            ? LocalDateBounds::startOfDayUtc((string) $filters['from'])
            : null;
        $to = isset($filters['to']) && $filters['to'] !== null && $filters['to'] !== ''
            ? LocalDateBounds::nextDayStartUtc((string) $filters['to'])
            : null;

        $refunds = OrderRefund::query()
            ->where('status', OrderRefund::CONFIRMED)
            ->when($from !== null, fn ($query) => $query->where('confirmed_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('confirmed_at', '<', $to))
            ->get(['amount_dong', 'is_sandbox']);

        $realRefundTotal = 0;
        $sandboxRefundTotal = 0;
        $realRefundCount = 0;

        foreach ($refunds as $refund) {
            if ((bool) $refund->is_sandbox) {
                $sandboxRefundTotal += (int) $refund->amount_dong;
            } else {
                $realRefundTotal += (int) $refund->amount_dong;
                $realRefundCount++;
            }
        }

        $exchangeRequests = AfterSaleRequest::query()
            ->where('type', AfterSaleRequest::TYPE_EXCHANGE)
            ->where('status', AfterSaleRequest::STATUS_COMPLETED)
            ->when($from !== null, fn ($query) => $query->where('completed_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('completed_at', '<', $to))
            ->with(['items:id,after_sale_request_id,quantity'])
            ->get();

        $exchangeQuantity = 0;

        foreach ($exchangeRequests as $request) {
            foreach ($request->items as $item) {
                $exchangeQuantity += (int) $item->quantity;
            }
        }

        $returnRequests = AfterSaleRequest::query()
            ->where('type', AfterSaleRequest::TYPE_RETURN_REFUND)
            ->where('status', AfterSaleRequest::STATUS_COMPLETED)
            ->when($from !== null, fn ($query) => $query->where('completed_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('completed_at', '<', $to))
            ->with(['items:id,after_sale_request_id,quantity,received_quantity'])
            ->get();

        $returnQuantity = 0;

        foreach ($returnRequests as $request) {
            foreach ($request->items as $item) {
                $returnQuantity += (int) ($item->received_quantity ?? $item->quantity);
            }
        }

        return [
            'filters' => [
                'from' => isset($filters['from']) && $filters['from'] !== '' ? (string) $filters['from'] : null,
                'to' => isset($filters['to']) && $filters['to'] !== '' ? (string) $filters['to'] : null,
            ],
            'summary' => [
                'refund_total_dong' => $realRefundTotal,
                'sandbox_refund_total_dong' => $sandboxRefundTotal,
                'refund_count' => $realRefundCount,
                'exchange_quantity' => $exchangeQuantity,
                'exchange_count' => $exchangeRequests->count(),
                'return_quantity' => $returnQuantity,
                'return_count' => $returnRequests->count(),
            ],
        ];
    }

    /**
     * @return array{paid_dong:int, confirmed_dong:int, held_dong:int, refundable_dong:int}
     */
    public function refundTotals(Order $order): array
    {
        return $this->accounting->refundTotals($order);
    }

    /**
     * @return array<int, int>
     */
    private function refundQuantityMap(AfterSaleRequest $request): array
    {
        $quantities = [];

        foreach ($request->items()->get() as $item) {
            $quantity = $request->type === AfterSaleRequest::TYPE_RETURN_REFUND
                ? (int) ($item->received_quantity ?? $item->quantity)
                : (int) $item->quantity;
            $quantities[(int) $item->order_item_id] = $quantity;
        }

        return $quantities;
    }

    /**
     * @return array{0: Order, 1: AfterSaleRequest}
     */
    private function lockContext(int $id): array
    {
        $preview = AfterSaleRequest::query()->findOrFail($id);
        $order = Order::query()->lockForUpdate()->findOrFail($preview->order_id);
        $order->load('items.variant');
        $request = AfterSaleRequest::query()->lockForUpdate()->findOrFail($id);
        $request->setRelation('order', $order);

        return [$order, $request];
    }

    /**
     * @return array{0: Order, 1: AfterSaleRequest}
     */
    private function lockOwned(int $id, Customer $customer): array
    {
        $owned = AfterSaleRequest::query()
            ->whereKey($id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();
        $order = Order::query()->lockForUpdate()->findOrFail($owned->order_id);
        $order->load('items.variant');
        $request = AfterSaleRequest::query()->lockForUpdate()->findOrFail($id);
        $request->setRelation('order', $order);

        return [$order, $request];
    }

    private function freshRequest(int $id): AfterSaleRequest
    {
        return AfterSaleRequest::query()
            ->with(['order', 'items', 'evidence', 'events', 'refund', 'exchangeOrder'])
            ->findOrFail($id);
    }

    private function assertReplacementVariant(?OrderItem $orderItem, int $replacementVariantId, int $quantity): ProductVariant
    {
        if ($orderItem === null || $orderItem->variant === null) {
            throw new CheckoutException('invalid_replacement_variant', 'Sản phẩm gốc không có biến thể hợp lệ để đổi.', [], 422);
        }

        $replacement = ProductVariant::query()->find($replacementVariantId);

        if ($replacement === null || ! $replacement->is_active) {
            throw new CheckoutException('invalid_replacement_variant', 'Phân loại thay thế không tồn tại hoặc đã ngừng bán.', [], 422);
        }

        if ((int) $replacement->product_id !== (int) $orderItem->variant->product_id) {
            throw new CheckoutException('invalid_replacement_variant', 'Chỉ được đổi sang biến thể cùng sản phẩm.', [], 422);
        }

        if (Money::toCents((string) $replacement->price) !== Money::toCents((string) $orderItem->price)) {
            throw new CheckoutException('replacement_price_mismatch', 'Chỉ được đổi ngang giá trị sản phẩm tại thời điểm đặt hàng.', [], 422);
        }

        if ($this->inventory->availableFor((int) $replacement->id) < $quantity) {
            throw new CheckoutException('replacement_out_of_stock', 'Không còn đủ tồn kho sản phẩm thay thế.', [], 422);
        }

        return $replacement;
    }

    /**
     * @return array<string, mixed>
     */
    private function replacementSnapshot(ProductVariant $variant): array
    {
        $options = is_array($variant->options_summary) ? $variant->options_summary : [];
        $parts = array_values(array_filter(array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $options), fn ($value) => $value !== ''));

        return [
            'id' => (int) $variant->id,
            'sku' => (string) $variant->sku,
            'title' => $parts === [] ? (string) $variant->sku : implode(' / ', $parts),
            'price_dong' => Money::centsToDong(Money::toCents((string) $variant->price)),
            'options_summary' => $options === [] ? null : $options,
        ];
    }

    /**
     * @return array{name:string, address:string, store_name:string}
     */
    private function returnAddressSnapshot(): array
    {
        $location = Location::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first(['name', 'address']);
        $storeName = (string) (tenant('store_name') ?? tenant('id') ?? '');

        return [
            'name' => (string) ($location?->name ?: $storeName),
            'address' => (string) ($location?->address ?? ''),
            'store_name' => $storeName,
        ];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function assertPermission(array $permissions, string $permission): void
    {
        if (in_array('*', $permissions, true) || in_array($permission, $permissions, true)) {
            return;
        }

        throw new CheckoutException(
            'insufficient_permission',
            'Forbidden: Insufficient permissions.',
            ['required_permissions' => [$permission]],
            403,
        );
    }

    private function assertOwner(string $role): void
    {
        if ($role === 'owner') {
            return;
        }

        throw new CheckoutException('owner_only', 'Chỉ chủ cửa hàng được thực hiện thao tác hoàn tiền.', [], 403);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function recordPaymentEvent(
        Order $order,
        string $eventType,
        string $actorType,
        int $actorId,
        int $amount,
        ?string $reference,
        ?string $note,
        array $meta,
    ): void {
        PaymentEvent::create([
            'order_id' => $order->id,
            'event_type' => $eventType,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'amount_dong' => $amount,
            'is_sandbox' => $this->accounting->isSandbox($order),
            'evidence_type' => 'after_sale',
            'evidence_reference' => $reference,
            'note' => $note,
            'meta' => $meta,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function payloadHash(array $data): string
    {
        $items = [];

        foreach (($data['items'] ?? []) as $line) {
            $items[] = [
                'order_item_id' => (int) ($line['order_item_id'] ?? 0),
                'quantity' => (int) ($line['quantity'] ?? 0),
                'replacement_variant_id' => isset($line['replacement_variant_id']) ? (int) $line['replacement_variant_id'] : null,
            ];
        }

        usort($items, fn (array $a, array $b): int => $a['order_item_id'] <=> $b['order_item_id']);
        $evidenceIds = array_map('intval', (array) ($data['evidence_ids'] ?? []));
        sort($evidenceIds);

        $normalized = [
            'type' => (string) ($data['type'] ?? ''),
            'reason_code' => (string) ($data['reason_code'] ?? ''),
            'reason_note' => trim((string) ($data['reason_note'] ?? '')),
            'items' => $items,
            'amount_mode' => $data['amount_mode'] ?? null,
            'custom_amount_dong' => isset($data['custom_amount_dong']) ? (int) $data['custom_amount_dong'] : null,
            'shipping_address' => $data['shipping_address'] ?? null,
            'bank_name' => trim((string) ($data['bank_name'] ?? '')),
            'bank_account_number' => trim((string) ($data['bank_account_number'] ?? '')),
            'bank_account_holder' => trim((string) ($data['bank_account_holder'] ?? '')),
            'evidence_ids' => $evidenceIds,
            'confirmed_responsibility' => filter_var($data['confirmed_responsibility'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        return hash_hmac('sha256', (string) json_encode($normalized), (string) config('app.key'));
    }
}
