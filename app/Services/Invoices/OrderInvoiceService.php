<?php

namespace App\Services\Invoices;

use App\Models\BankHubPayment;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Illuminate\Support\Facades\DB;

class OrderInvoiceService
{
    public const FORMAT_A4 = 'A4';

    public const FORMAT_K80 = 'K80';

    public function issueForOrder(Order $order, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($order, $actorId) {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $lockedOrder->load(['items', 'bankHubPayment', 'paymentEvents']);

            $existing = Invoice::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $this->applyCurrentPaymentState($existing, $lockedOrder);

                return ['invoice' => $existing->fresh(), 'created' => false];
            }

            $sequence = $this->nextSequenceNumber();
            $snapshot = $this->buildSnapshot($lockedOrder);

            $invoice = Invoice::create([
                'order_id' => $lockedOrder->id,
                'invoice_number' => $this->formatInvoiceNumber($sequence),
                'total_amount' => Money::toDecimal((int) $snapshot['totals']['grand_total_dong']),
                'vat_amount' => Money::toDecimal((int) $snapshot['totals']['tax_dong']),
                'status' => 'issued',
                'kind' => $snapshot['kind'],
                'snapshot' => $snapshot,
                'issued_at' => now(),
                'issued_by' => $actorId,
            ]);

            return ['invoice' => $invoice->fresh(), 'created' => true];
        });
    }

    public function refreshPaymentState(Invoice $invoice): Invoice
    {
        if ($invoice->status === 'void') {
            return $invoice;
        }

        return DB::transaction(function () use ($invoice) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'void') {
                return $locked;
            }

            $order = Order::query()
                ->with(['items', 'bankHubPayment', 'paymentEvents'])
                ->findOrFail($locked->order_id);

            $this->applyCurrentPaymentState($locked, $order);

            return $locked->fresh();
        });
    }

    public function void(Invoice $invoice, string $reason, ?int $actorId = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actorId) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'void') {
                throw new InvoiceOperationException('invoice_already_voided', 'Hóa đơn đã bị hủy trước đó.');
            }

            $locked->update([
                'status' => 'void',
                'voided_at' => now(),
                'voided_by' => $actorId,
                'void_reason' => $reason,
            ]);

            return $locked->fresh();
        });
    }

    public function documentData(Invoice $invoice, string $format, bool $isHtml = false): array
    {
        $snapshot = is_array($invoice->snapshot) ? $invoice->snapshot : [];
        $kind = (string) ($snapshot['kind'] ?? $invoice->kind ?? 'slip');
        $isReceipt = $kind === 'receipt';

        return [
            'invoice' => $invoice,
            'snapshot' => $snapshot,
            'format' => $format,
            'isHtml' => $isHtml,
            'isVoid' => $invoice->status === 'void',
            'isReceipt' => $isReceipt,
            'title' => $isReceipt ? 'BIÊN NHẬN THANH TOÁN' : 'PHIẾU BÁN HÀNG — CÒN PHẢI THU',
        ];
    }

    public function renderPdf(Invoice $invoice, string $format): DomPdfDocument
    {
        $pdf = Pdf::loadView('pdf.order-document', $this->documentData($invoice, $format, false));

        $pdf->setOption('isRemoteEnabled', false);
        $pdf->setOption('isPhpEnabled', false);
        $pdf->setOption('defaultFont', 'DejaVu Sans');

        if ($format === self::FORMAT_K80) {
            $pdf->setPaper([0.0, 0.0, 80 * 72 / 25.4, 200 * 72 / 25.4], 'portrait');
        } else {
            $pdf->setPaper('A4', 'portrait');
        }

        return $pdf;
    }

    public function documentFilename(Invoice $invoice, string $format): string
    {
        $prefix = $invoice->kind === 'receipt' ? 'bien-nhan' : 'phieu-ban-hang';
        $number = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->invoice_number) ?: 'invoice-'.$invoice->id;

        return sprintf('%s-%s-%s.pdf', $prefix, trim((string) $number, '-'), strtolower($format));
    }

    private function applyCurrentPaymentState(Invoice $invoice, Order $order): void
    {
        $fresh = $this->buildSnapshot($order);
        $snapshot = is_array($invoice->snapshot) ? $invoice->snapshot : [];

        if ($snapshot === []) {
            $snapshot = $fresh;
        } else {
            $grand = (int) ($snapshot['totals']['grand_total_dong'] ?? $fresh['totals']['grand_total_dong']);
            $paid = (int) $fresh['totals']['paid_dong'];

            $snapshot['kind'] = ($grand <= 0 || $paid >= $grand) ? 'receipt' : 'slip';
            $snapshot['sandbox'] = $fresh['sandbox'];
            $snapshot['order']['status'] = $fresh['order']['status'];
            $snapshot['order']['financial_status'] = $fresh['order']['financial_status'];
            $snapshot['order']['fulfillment_status'] = $fresh['order']['fulfillment_status'];
            $snapshot['payment'] = $fresh['payment'];
            $snapshot['totals']['paid_dong'] = $paid;
            $snapshot['totals']['outstanding_dong'] = max(0, $grand - $paid);
        }

        if ($invoice->kind !== $snapshot['kind'] || $invoice->snapshot != $snapshot) {
            $invoice->update([
                'kind' => $snapshot['kind'],
                'snapshot' => $snapshot,
            ]);
        }
    }

    private function buildSnapshot(Order $order): array
    {
        $order->loadMissing(['items', 'bankHubPayment', 'paymentEvents']);

        $items = [];
        foreach ($order->items->sortBy('id')->values() as $item) {
            $lineTotal = Money::centsToDong(Money::toCents((string) $item->total));
            $discount = (int) ($item->discount_dong ?? 0);
            $lineNet = (int) ($item->line_net_dong ?? 0);
            if ($lineNet === 0 && $lineTotal > 0) {
                $lineNet = max(0, $lineTotal - $discount);
            }

            $items[] = [
                'product_name' => (string) $item->product_name,
                'variant_title' => $item->variant_title,
                'sku' => (string) $item->sku,
                'quantity' => (int) $item->quantity,
                'unit_price_dong' => Money::centsToDong(Money::toCents((string) $item->price)),
                'line_total_dong' => $lineTotal,
                'discount_dong' => $discount,
                'line_net_dong' => $lineNet,
                'options' => is_array($item->options_snapshot) ? $item->options_snapshot : null,
            ];
        }

        $subtotal = Money::centsToDong(Money::toCents((string) ($order->subtotal ?? 0)));
        $discount = Money::centsToDong(Money::toCents((string) ($order->discount_total ?? 0)));
        $shipping = Money::centsToDong(Money::toCents((string) ($order->shipping_total ?? 0)));
        $grand = $order->grandTotalDong();
        $tax = (int) ($order->pricing_snapshot['tax_dong'] ?? $order->tax_profile['amount_dong'] ?? 0);
        $tax = max(0, $tax);
        $sandbox = $this->isSandbox($order);
        $paid = $this->paidDong($order, $grand);
        $outstanding = max(0, $grand - $paid);
        $kind = ($grand <= 0 || $paid >= $grand) ? 'receipt' : 'slip';
        $payment = $order->bankHubPayment;
        $paidEvent = $order->paymentEvents
            ->filter(fn (PaymentEvent $event) => in_array($event->event_type, [
                PaymentEvent::BANK_IPN_MATCHED,
                PaymentEvent::MERCHANT_REMITTED,
            ], true))
            ->sortByDesc('id')
            ->first();
        $paidAt = $paidEvent?->occurred_at?->toIso8601String()
            ?? $order->cod_remitted_at?->toIso8601String()
            ?? $payment?->paid_at?->toIso8601String();
        $reference = $payment?->transaction_id ?? $paidEvent?->evidence_reference;

        $storeName = trim((string) (tenant('store_name') ?? tenant('id') ?? 'Cửa hàng'));

        return [
            'version' => 1,
            'kind' => $kind,
            'sandbox' => $sandbox,
            'currency' => 'VND',
            'seller' => [
                'name' => $storeName !== '' ? $storeName : 'Cửa hàng',
            ],
            'order' => [
                'id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
                'created_at' => $order->created_at?->toIso8601String(),
                'status' => (string) $order->status,
                'financial_status' => (string) $order->financial_status,
                'fulfillment_status' => (string) $order->fulfillment_status,
                'payment_method' => (string) $order->payment_method,
                'customer' => [
                    'name' => (string) $order->customer_name,
                    'phone' => $this->maskPhone($order->customer_phone),
                    'email' => $this->maskEmail($order->customer_email),
                    'shipping_address' => $order->shipping_address,
                ],
            ],
            'items' => $items,
            'totals' => [
                'subtotal_dong' => $subtotal,
                'discount_dong' => $discount,
                'shipping_dong' => $shipping,
                'tax_dong' => $tax,
                'grand_total_dong' => $grand,
                'paid_dong' => $paid,
                'outstanding_dong' => $outstanding,
            ],
            'payment' => [
                'method' => (string) $order->payment_method,
                'is_sandbox' => $sandbox,
                'paid_at' => $paidAt,
                'bank_name' => $payment?->bank_name,
                'account_holder' => $payment?->account_holder,
                'account_number_masked' => $this->maskAccount($payment?->account_number),
                'transaction_reference_masked' => $this->maskReference($reference),
            ],
            'issued_at' => now()->toIso8601String(),
        ];
    }

    private function paidDong(Order $order, int $grandDong): int
    {
        if ($order->financial_status !== 'paid') {
            return 0;
        }

        if ($order->payment_method === 'cod') {
            if ($order->cod_remitted_dong !== null) {
                return max(0, min($grandDong, (int) $order->cod_remitted_dong));
            }

            if ($order->cod_collected_dong !== null) {
                return max(0, min($grandDong, (int) $order->cod_collected_dong));
            }
        }

        if ($order->payment_method === 'banking') {
            $payment = $order->relationLoaded('bankHubPayment')
                ? $order->bankHubPayment
                : BankHubPayment::query()->find($order->id);

            if ($payment !== null && $payment->paid_at !== null) {
                return max(0, min($grandDong, (int) $payment->amount_vnd));
            }
        }

        return max(0, $grandDong);
    }

    private function isSandbox(Order $order): bool
    {
        if ($order->payment_method !== 'banking') {
            return false;
        }

        if ($order->paymentEvents->contains(
            fn (PaymentEvent $event) => $event->event_type === PaymentEvent::BANK_IPN_MATCHED && (bool) $event->is_sandbox,
        )) {
            return true;
        }

        return $order->relationLoaded('bankHubPayment')
            ? $order->bankHubPayment !== null
            : BankHubPayment::query()->where('order_id', $order->id)->exists();
    }

    private function nextSequenceNumber(): int
    {
        $row = DB::table('invoice_number_sequences')->where('name', 'invoice')->lockForUpdate()->first();

        if ($row === null) {
            DB::table('invoice_number_sequences')->insert([
                'name' => 'invoice',
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::table('invoice_number_sequences')->where('name', 'invoice')->lockForUpdate()->first();
        }

        $next = ((int) $row->last_number) + 1;
        DB::table('invoice_number_sequences')
            ->where('name', 'invoice')
            ->update(['last_number' => $next, 'updated_at' => now()]);

        return $next;
    }

    private function formatInvoiceNumber(int $sequence): string
    {
        $tenantId = (string) (tenant('id') ?? 'shop');
        $shop = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $tenantId));
        $shop = substr($shop, 0, 6) ?: 'SHOP';

        return sprintf('HD-%s-%s-%06d', $shop, now()->format('Ymd'), $sequence);
    }

    private function maskPhone(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $length = strlen($value);
        if ($length <= 5) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 3).str_repeat('*', $length - 5).substr($value, -2);
    }

    private function maskEmail(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || ! str_contains($value, '@')) {
            return $value === '' ? null : str_repeat('*', strlen($value));
        }

        [$local, $domain] = explode('@', $value, 2);

        return substr($local, 0, 1).'***@'.$domain;
    }

    private function maskAccount(?string $value): ?string
    {
        $value = preg_replace('/\s+/', '', (string) $value);

        if ($value === null || $value === '') {
            return null;
        }

        $length = strlen($value);

        return str_repeat('*', max(0, $length - 4)).substr($value, -4);
    }

    private function maskReference(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $length = strlen($value);

        return str_repeat('*', max(0, $length - 4)).substr($value, -4);
    }
}
