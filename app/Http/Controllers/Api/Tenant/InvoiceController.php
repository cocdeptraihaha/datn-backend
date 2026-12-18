<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreInvoiceRequest;
use App\Http\Resources\InvoiceResource;
use App\Http\Responses\ApiResponse;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Services\Invoices\InvoiceOperationException;
use App\Services\Invoices\OrderInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    public function __construct(private readonly OrderInvoiceService $invoices) {}

    public function index(): JsonResponse
    {
        return ApiResponse::paginated(
            Invoice::paginate(15)->through(fn (Invoice $invoice) => InvoiceResource::make($invoice)->resolve()),
        );
    }

    public function show(Invoice $invoice): JsonResponse
    {
        return ApiResponse::item(InvoiceResource::make($invoice));
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $order = Order::query()->findOrFail((int) $request->validated('order_id'));
        $result = $this->invoices->issueForOrder($order, $this->actorId($request));

        // Bản gốc trả 201 với body là chính model và không có `message`.
        return ApiResponse::item(InvoiceResource::make($result['invoice']), $result['created'] ? 201 : 200);
    }

    public function print(Request $request, Invoice $invoice): Response
    {
        $format = $this->resolveFormat($request);
        $invoice = $this->invoices->refreshPaymentState($invoice);

        return response()->view('pdf.order-document', $this->invoices->documentData($invoice, $format, true), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function pdf(Request $request, Invoice $invoice): Response
    {
        $format = $this->resolveFormat($request);
        $invoice = $this->invoices->refreshPaymentState($invoice);

        return $this->invoices->renderPdf($invoice, $format)
            ->download($this->invoices->documentFilename($invoice, $format));
    }

    public function void(Request $request, Invoice $invoice): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $invoice = $this->invoices->void($invoice, trim((string) $validated['reason']), $this->actorId($request));
        } catch (InvoiceOperationException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->reason,
            ], $exception->status);
        }

        return ApiResponse::item(InvoiceResource::make($invoice));
    }

    public function receipt(Request $request, mixed $id): Response|JsonResponse
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403, 'Tài khoản không phải khách hàng.');

        $query = $customer->orders();
        $order = is_numeric($id)
            ? $query->whereKey((int) $id)->first()
            : $query->where('order_number', (string) $id)->first();
        abort_if($order === null, 404);

        $format = $this->resolveFormat($request);

        if ($order->financial_status !== 'paid') {
            return response()->json([
                'message' => 'Đơn hàng chưa thanh toán đầy đủ, chưa có biên nhận.',
                'code' => 'receipt_requires_paid_order',
            ], 409);
        }

        $result = $this->invoices->issueForOrder($order, null);
        $invoice = $this->invoices->refreshPaymentState($result['invoice']);

        if ($invoice->status === 'void') {
            return response()->json([
                'message' => 'Hóa đơn đã bị hủy.',
                'code' => 'invoice_voided',
            ], 409);
        }

        if ($invoice->kind !== 'receipt') {
            return response()->json([
                'message' => 'Đơn hàng chưa thanh toán đầy đủ, chưa có biên nhận.',
                'code' => 'receipt_requires_paid_order',
            ], 409);
        }

        return $this->invoices->renderPdf($invoice, $format)
            ->download($this->invoices->documentFilename($invoice, $format));
    }

    private function resolveFormat(Request $request): string
    {
        $raw = $request->query('format');
        $format = $raw === null ? OrderInvoiceService::FORMAT_A4 : strtoupper(trim((string) $raw));

        if (! in_array($format, [OrderInvoiceService::FORMAT_A4, OrderInvoiceService::FORMAT_K80], true)) {
            throw ValidationException::withMessages([
                'format' => ['Định dạng in phải là A4 hoặc K80.'],
            ]);
        }

        return $format;
    }

    private function actorId(Request $request): ?int
    {
        $id = $request->user()?->getKey();

        return $id === null ? null : (int) $id;
    }
}
