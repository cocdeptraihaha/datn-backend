<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AfterSaleEvidence;
use App\Models\AfterSaleRequest;
use App\Models\Customer;
use App\Services\AfterSales\AfterSaleEligibilityService;
use App\Services\AfterSales\AfterSaleEvidenceService;
use App\Services\AfterSales\AfterSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CustomerAfterSaleController extends Controller
{
    public function __construct(
        private readonly AfterSaleService $service,
        private readonly AfterSaleEligibilityService $eligibility,
        private readonly AfterSaleEvidenceService $evidence,
    ) {}

    public function eligibility(Request $request, string $orderNumber): JsonResponse
    {
        $order = $request->user()->orders()
            ->with('items.variant')
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return ApiResponse::item($this->eligibility->forOrder($order));
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(AfterSaleRequest::STATUSES)],
            'status_group' => ['nullable', 'string', Rule::in(array_keys(AfterSaleRequest::STATUS_GROUPS))],
            'order_number' => ['nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $customer = $this->customer($request);
        $filters = $validated;

        if (! empty($validated['order_number'])) {
            $order = $customer->orders()->where('order_number', $validated['order_number'])->first();
            $filters['order_id'] = $order?->id ?? 0;
        }

        $result = $this->service->paginate($filters, $this->viewer($customer), (int) $customer->id);

        return ApiResponse::paginated($result['paginator'], $result['meta']);
    }

    public function store(Request $request, string $orderNumber): JsonResponse
    {
        $customer = $this->customer($request);
        $order = $customer->orders()->where('order_number', $orderNumber)->firstOrFail();
        $type = (string) $request->input('type');
        $isExchange = $type === AfterSaleRequest::TYPE_EXCHANGE;
        $isRefund = in_array($type, AfterSaleRequest::REFUND_TYPES, true);

        $rules = [
            'type' => ['required', 'string', Rule::in(AfterSaleRequest::TYPES)],
            'reason_code' => ['required', 'string', Rule::in(AfterSaleRequest::REASON_CODES[$type] ?? [])],
            'reason_note' => $request->input('reason_code') === 'other'
                ? ['required', 'string', 'max:1000']
                : ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.replacement_variant_id' => $isExchange
                ? ['required', 'integer', 'min:1']
                : ['prohibited'],
            'evidence_ids' => ['nullable', 'array', 'max:6'],
            'evidence_ids.*' => ['integer', 'min:1', 'distinct'],
            'confirmed_responsibility' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'uuid'],
        ];

        if ($isExchange) {
            $rules['shipping_address'] = ['required', 'array'];
            $rules['shipping_address.street'] = ['required', 'string', 'max:255'];
            $rules['shipping_address.city'] = ['required', 'string', 'max:255'];
            $rules['shipping_address.ward'] = ['nullable', 'string', 'max:255'];
            $rules['shipping_address.province_code'] = ['nullable', 'integer'];
            $rules['shipping_address.ward_code'] = ['nullable', 'integer'];
            $rules['shipping_address.name'] = ['nullable', 'string', 'max:255'];
            $rules['shipping_address.phone'] = ['nullable', 'string', 'max:32'];
        }

        if ($isRefund) {
            $rules['amount_mode'] = ['required', 'string', Rule::in(['computed', 'custom'])];
            $rules['custom_amount_dong'] = $request->input('amount_mode') === 'custom'
                ? ['required', 'integer', 'min:1']
                : ['nullable', 'integer', 'min:1'];
            $rules['bank_name'] = ['required', 'string', 'max:120'];
            $rules['bank_account_number'] = ['required', 'string', 'regex:/^[0-9]{4,34}$/'];
            $rules['bank_account_holder'] = ['required', 'string', 'max:120'];
        }

        $validated = $request->validate($rules);

        try {
            $data = $this->service->create($order, $customer, $validated, $this->viewer($customer));
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã gửi yêu cầu.', [], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $this->service->findForCustomer($id, $customer);

        return ApiResponse::item($this->service->present(AfterSaleRequest::query()->findOrFail($id), $this->viewer($customer)));
    }

    public function updateBankAccount(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:120'],
            'bank_account_number' => ['required', 'string', 'regex:/^[0-9]{4,34}$/'],
            'bank_account_holder' => ['required', 'string', 'max:120'],
            'confirmed' => ['required', 'accepted'],
        ]);

        try {
            $data = $this->service->updateBankAccount($id, $customer, $validated, $this->viewer($customer));
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã cập nhật tài khoản nhận tiền.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);

        try {
            $data = $this->service->cancel($id, $customer, $this->viewer($customer));
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã hủy yêu cầu.');
    }

    public function updateReturnShipment(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $validated = $request->validate([
            'carrier' => ['required', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:120'],
        ]);

        try {
            $data = $this->service->updateReturnShipment($id, $customer, $validated, $this->viewer($customer));
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã cập nhật thông tin vận chuyển trả hàng.');
    }

    public function respondConversion(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $validated = $request->validate([
            'accept' => ['required', 'boolean'],
        ]);

        try {
            $data = $this->service->respondConversion($id, $customer, (bool) filter_var($validated['accept'], FILTER_VALIDATE_BOOLEAN), $this->viewer($customer));
        } catch (CheckoutException $exception) {
            return $this->exceptionResponse($exception);
        }

        return ApiResponse::entity($data, 'Đã gửi phản hồi chuyển hình thức xử lý.');
    }

    public function uploadEvidence(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:30720'],
        ]);
        $customer = $this->customer($request);

        try {
            $evidence = $this->evidence->storeCustomerFile($request->file('file'), (int) $customer->id);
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
        ], 'Đã tải lên minh chứng.', [], 201);
    }

    public function evidenceFile(Request $request, int $id): Response
    {
        $customer = $this->customer($request);
        $evidence = AfterSaleEvidence::query()->findOrFail($id);

        if (! $this->evidence->customerCanAccess($evidence, (int) $customer->id)) {
            abort(404);
        }

        return $this->evidence->stream($evidence);
    }

    private function customer(Request $request): Customer
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return $customer;
    }

    /**
     * @return array<string, mixed>
     */
    private function viewer(Customer $customer): array
    {
        return ['type' => 'customer', 'customer_id' => (int) $customer->id, 'permissions' => []];
    }

    private function exceptionResponse(CheckoutException $exception): JsonResponse
    {
        $body = ['message' => $exception->getMessage(), 'code' => $exception->reason];

        if ($exception->context !== []) {
            $body['details'] = $exception->context;
        }

        return response()->json($body, $exception->status);
    }
}
