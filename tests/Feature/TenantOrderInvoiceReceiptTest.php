<?php

namespace Tests\Feature;

use App\Models\BankHubPayment;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class TenantOrderInvoiceReceiptTest extends TenantApiTestCase
{
    public function test_store_derives_snapshot_totals_and_masks_sensitive_fields(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->update(['store_name' => 'Cửa hàng Test']);
        $order = $this->richOrder();

        $response = $this->postJson($this->adminUrl('admin/invoices'), [
            'order_id' => $order->id,
            'invoice_number' => 'CLIENT-NUMBER',
            'total_amount' => 1,
            'vat_amount' => 99999,
            'status' => 'paid',
        ])->assertCreated();

        $response->assertJsonPath('data.kind', 'slip')
            ->assertJsonPath('data.sandbox', true)
            ->assertJsonPath('data.paid_amount', 0)
            ->assertJsonPath('data.outstanding_amount', 195000)
            ->assertJsonPath('data.snapshot.seller.name', 'Cửa hàng Test')
            ->assertJsonPath('data.snapshot.items.0.product_name', 'Áo thun Đà Nẵng')
            ->assertJsonPath('data.snapshot.items.0.variant_title', 'Size L / Màu xanh')
            ->assertJsonPath('data.snapshot.items.0.sku', 'AT-L-XANH')
            ->assertJsonPath('data.snapshot.items.0.unit_price_dong', 100000)
            ->assertJsonPath('data.snapshot.items.0.quantity', 2)
            ->assertJsonPath('data.snapshot.items.0.discount_dong', 10000)
            ->assertJsonPath('data.snapshot.items.0.line_net_dong', 190000)
            ->assertJsonPath('data.snapshot.totals.subtotal_dong', 200000)
            ->assertJsonPath('data.snapshot.totals.discount_dong', 10000)
            ->assertJsonPath('data.snapshot.totals.shipping_dong', 5000)
            ->assertJsonPath('data.snapshot.totals.tax_dong', 0)
            ->assertJsonPath('data.snapshot.totals.grand_total_dong', 195000)
            ->assertJsonPath('data.snapshot.order.customer.phone', '090*****67')
            ->assertJsonPath('data.snapshot.order.customer.email', 'k***@example.test')
            ->assertJsonPath('data.snapshot.payment.account_number_masked', '******7890');

        $this->assertStringStartsWith('HD-', (string) $response->json('data.invoice_number'));
        $this->assertNotSame('CLIENT-NUMBER', $response->json('data.invoice_number'));
        $this->assertEquals(195000, (float) $response->json('data.total_amount'));
        $this->assertEquals(0, (float) $response->json('data.vat_amount'));

        $encoded = json_encode($response->json());
        $this->assertStringNotContainsString('0901234567', $encoded);
        $this->assertStringNotContainsString('khach.rieng@example.test', $encoded);
        $this->assertStringNotContainsString('1234567890', $encoded);
    }

    public function test_unpaid_slip_becomes_paid_receipt_on_reprint_with_the_same_number(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->richOrder();
        $created = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])->assertCreated();
        $invoiceId = $created->json('data.id');
        $number = $created->json('data.invoice_number');

        $print = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/print?format=K80"))->assertOk();
        $html = $print->getContent();
        $this->assertStringContainsString('PHIẾU BÁN HÀNG', $html);
        $this->assertStringContainsString('CÒN PHẢI THU', $html);
        $this->assertStringContainsString('BẢN MÔ PHỎNG SANDBOX', $html);
        $this->assertStringContainsString('format-k80', $html);
        $this->assertStringContainsString('090*****67', $html);
        $this->assertStringNotContainsString('0901234567', $html);
        $this->assertStringNotContainsString('khach.rieng@example.test', $html);
        $this->assertStringNotContainsString('1234567890', $html);
        $this->assertStringNotContainsString('http://', $html);
        $this->assertStringNotContainsString('https://', $html);

        $order->update(['financial_status' => 'paid']);
        BankHubPayment::query()->where('order_id', $order->id)->update([
            'paid_at' => now(),
            'transaction_id' => 'TX-99887766',
        ]);

        $receiptHtml = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/print?format=A4"))->assertOk()->getContent();
        $this->assertStringContainsString('BIÊN NHẬN THANH TOÁN', $receiptHtml);
        $this->assertStringNotContainsString('PHIẾU BÁN HÀNG', $receiptHtml);
        $this->assertStringContainsString('195.000 đ', $receiptHtml);

        $invoice = Invoice::query()->findOrFail($invoiceId);
        $this->assertSame('receipt', $invoice->kind);
        $this->assertSame($number, $invoice->invoice_number);
        $this->assertSame(195000, $invoice->snapshot['totals']['paid_dong']);
        $this->assertSame(0, $invoice->snapshot['totals']['outstanding_dong']);

        $this->getJson($this->adminUrl("admin/invoices/{$invoiceId}"))
            ->assertOk()
            ->assertJsonPath('data.kind', 'receipt')
            ->assertJsonPath('data.paid_amount', 195000)
            ->assertJsonPath('data.outstanding_amount', 0);
    }

    public function test_pdf_downloads_have_a4_and_k80_dimensions_and_real_vietnamese_content(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->richOrder();
        $order->update(['financial_status' => 'paid']);
        BankHubPayment::query()->where('order_id', $order->id)->update([
            'paid_at' => now(),
            'transaction_id' => 'TX-99887766',
        ]);
        $invoiceId = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])
            ->assertCreated()
            ->json('data.id');

        $a4 = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/pdf?format=A4"))->assertOk();
        $this->assertSame('application/pdf', $a4->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $a4->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.pdf', (string) $a4->headers->get('Content-Disposition'));
        $a4Pdf = $a4->getContent();
        $this->assertStringStartsWith('%PDF-', $a4Pdf);
        $this->exportSamples($invoiceId, ['A4' => $a4Pdf]);
        [$a4Width, $a4Height] = $this->mediaBox($a4Pdf);
        $this->assertEqualsWithDelta(595.28, $a4Width, 2.0);
        $this->assertEqualsWithDelta(841.89, $a4Height, 2.0);

        $k80 = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/pdf?format=K80"))->assertOk();
        $k80Pdf = $k80->getContent();
        $this->assertStringStartsWith('%PDF-', $k80Pdf);
        $this->exportSamples($invoiceId, ['A4' => $a4Pdf, 'K80' => $k80Pdf]);
        [$k80Width, $k80Height] = $this->mediaBox($k80Pdf);
        $this->assertEqualsWithDelta(80 * 72 / 25.4, $k80Width, 1.0);
        $this->assertEqualsWithDelta(200 * 72 / 25.4, $k80Height, 2.0);

        $pdfText = $this->decodedPdfText($a4Pdf);
        $this->assertStringContainsString('DejaVuSans', $a4Pdf);
        $this->assertStringContainsString('BIÊN NHẬN THANH TOÁN', $pdfText);
        $this->assertStringContainsString('195.000', $pdfText);
    }

    public function test_void_requires_a_reason_marks_once_and_watermarks_reprint(): void
    {
        [, $user] = $this->actingAsTenantRole('owner');
        $order = $this->richOrder();
        $invoiceId = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])
            ->assertCreated()
            ->json('data.id');

        $this->postJson($this->adminUrl("admin/invoices/{$invoiceId}/void"), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $voided = $this->postJson($this->adminUrl("admin/invoices/{$invoiceId}/void"), [
            'reason' => 'Khách hủy đơn',
        ])->assertOk();

        $voided->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.void_reason', 'Khách hủy đơn')
            ->assertJsonPath('data.voided_by', $user->id);
        $this->assertNotNull($voided->json('data.voided_at'));

        $this->postJson($this->adminUrl("admin/invoices/{$invoiceId}/void"), [
            'reason' => 'Lần hai',
        ])->assertStatus(409)->assertJsonPath('code', 'invoice_already_voided');

        $html = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/print?format=A4"))->assertOk()->getContent();
        $this->assertStringContainsString('ĐÃ HỦY', $html);
        $this->assertStringContainsString('Khách hủy đơn', $html);

        $replayed = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])->assertOk();
        $replayed->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.status', 'void');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_unsupported_print_format_is_rejected(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->richOrder();
        $invoiceId = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])->json('data.id');

        $this->getJson($this->adminUrl("admin/invoices/{$invoiceId}/pdf?format=A3"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['format']);
        $this->getJson($this->adminUrl("admin/invoices/{$invoiceId}/print?format=thermal"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['format']);
    }

    public function test_customer_receipt_is_own_paid_order_only_and_idempotent(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole('owner');
        [$customer, $token] = $this->makeCustomer($tenant->id, 'khach-a@example.test');

        $paidOrder = $this->simpleOrder($customer->id, 'ORD-RCPT-PAID', [
            'financial_status' => 'paid',
            'payment_method' => 'cod',
        ]);
        $unpaidOrder = $this->simpleOrder($customer->id, 'ORD-RCPT-UNPAID', [
            'financial_status' => 'pending',
        ]);
        $otherOrder = $this->simpleOrder(null, 'ORD-RCPT-OTHER', [
            'financial_status' => 'paid',
        ]);

        $unauthorized = $this->asCustomer($token)
            ->getJson($this->tenantUrl($domain, "customer/orders/{$unpaidOrder->id}/receipt"));
        $this->assertSame(409, $unauthorized->status(), $unauthorized->getContent());
        $unauthorized->assertJsonPath('code', 'receipt_requires_paid_order');
        $this->asCustomer($token)
            ->getJson($this->tenantUrl($domain, "customer/orders/{$otherOrder->id}/receipt"))
            ->assertNotFound();

        $first = $this->asCustomer($token)
            ->get($this->tenantUrl($domain, "customer/orders/{$paidOrder->id}/receipt?format=A4"));
        $this->assertSame(200, $first->status(), $first->getContent());
        $this->assertSame('application/pdf', $first->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $first->getContent());
        $number = Invoice::query()->where('order_id', $paidOrder->id)->value('invoice_number');
        $this->assertNotNull($number);

        $this->asCustomer($token)
            ->get($this->tenantUrl($domain, "customer/orders/{$paidOrder->id}/receipt?format=K80"))
            ->assertOk();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame($number, Invoice::query()->where('order_id', $paidOrder->id)->value('invoice_number'));

        $invoice = Invoice::query()->where('order_id', $paidOrder->id)->firstOrFail();
        $this->assertSame('receipt', $invoice->kind);
        $this->assertSame('issued', $invoice->status);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($owner);
        $this->withoutHeader('Authorization');
        $this->postJson($this->adminUrl("admin/invoices/{$invoice->id}/void"), ['reason' => 'Sai chứng từ'])
            ->assertOk();

        $this->asCustomer($token)
            ->getJson($this->tenantUrl($domain, "customer/orders/{$paidOrder->id}/receipt"))
            ->assertStatus(409)
            ->assertJsonPath('code', 'invoice_voided');
    }

    public function test_print_normalizes_associative_shipping_address_without_contact_or_codes(): void
    {
        $this->actingAsTenantRole('owner');
        $order = $this->richOrder();
        $order->update([
            'shipping_address' => [
                'recipient_name' => 'Nguyễn Bí Mật',
                'phone' => '0987654321',
                'street' => '42 Đường Hoa Sứ',
                'ward' => 'Phường 7',
                'district' => 'Quận Tân Bình',
                'city' => 'TP. Hồ Chí Minh',
                'province_code' => 987654,
                'ward_code' => 123987,
                'postal_code' => '700000',
                'country' => 'Việt Nam',
            ],
        ]);
        $invoiceId = $this->postJson($this->adminUrl('admin/invoices'), ['order_id' => $order->id])
            ->assertCreated()
            ->json('data.id');

        $html = $this->get($this->adminUrl("admin/invoices/{$invoiceId}/print?format=A4"))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('42 Đường Hoa Sứ', $html);
        $this->assertStringContainsString('Phường 7', $html);
        $this->assertStringContainsString('Quận Tân Bình', $html);
        $this->assertStringContainsString('TP. Hồ Chí Minh', $html);
        $this->assertStringContainsString('700000', $html);
        $this->assertStringContainsString('Việt Nam', $html);
        $this->assertStringNotContainsString('Nguyễn Bí Mật', $html);
        $this->assertStringNotContainsString('0987654321', $html);
        $this->assertStringNotContainsString('987654', $html);
        $this->assertStringNotContainsString('123987', $html);
    }

    private function richOrder(): Order
    {
        $number = 'ORD-RCPT-'.strtoupper(Str::random(6));
        $order = Order::create([
            'order_number' => $number,
            'customer_name' => 'Nguyễn Văn Khách',
            'customer_phone' => '0901234567',
            'customer_email' => 'khach.rieng@example.test',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'banking',
            'subtotal' => 200000,
            'discount_total' => 10000,
            'shipping_total' => 5000,
            'grand_total' => 195000,
            'shipping_address' => ['address' => '12 Lý Thái Tổ', 'city' => 'Hà Nội'],
            'tax_profile' => ['status' => 'unconfigured', 'amount_dong' => 0],
            'pricing_snapshot' => ['tax_dong' => 0, 'grand_total_dong' => 195000, 'currency' => 'VND'],
        ]);

        $order->items()->create([
            'product_name' => 'Áo thun Đà Nẵng',
            'variant_title' => 'Size L / Màu xanh',
            'sku' => 'AT-L-XANH',
            'price' => 100000,
            'quantity' => 2,
            'total' => 200000,
            'discount_dong' => 10000,
            'line_net_dong' => 190000,
            'options_snapshot' => ['size' => 'L', 'color' => 'Xanh'],
        ]);

        BankHubPayment::create([
            'order_id' => $order->id,
            'transfer_code' => 'BH'.Str::upper(Str::random(12)),
            'token_hash' => hash('sha256', Str::random(40)),
            'account_xid' => (string) Str::uuid(),
            'bank_bin' => '970405',
            'bank_name' => 'Ngân hàng Test',
            'account_number' => '1234567890',
            'account_holder' => 'CUA HANG TEST',
            'amount_vnd' => 195000,
        ]);

        return $order;
    }

    private function simpleOrder(?int $customerId, string $number, array $overrides = []): Order
    {
        $order = Order::create(array_merge([
            'order_number' => $number,
            'customer_id' => $customerId,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000001',
            'shipping_address' => ['city' => 'HCMC'],
            'subtotal' => 120000,
            'grand_total' => 120000,
        ], $overrides));

        $order->items()->create([
            'product_name' => 'Sản phẩm test',
            'variant_title' => 'Mặc định',
            'sku' => 'SKU-'.$order->id,
            'price' => 120000,
            'quantity' => 1,
            'total' => 120000,
            'line_net_dong' => 120000,
        ]);

        return $order;
    }

    private function makeCustomer(string $tenantId, string $email): array
    {
        $account = CustomerAccount::create([
            'name' => 'Khách Test',
            'email' => $email,
            'phone' => '0900000001',
            'password' => 'password123',
        ]);

        $token = $account->createToken('customer-session:'.$tenantId, [
            'customer',
            'tenant:'.$tenantId,
        ])->plainTextToken;

        $customer = Customer::create([
            'customer_account_id' => $account->id,
            'name' => 'Khách Test',
            'email' => $email,
            'phone' => '0900000001',
        ]);

        return [$customer, $token];
    }

    private function asCustomer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function mediaBox(string $pdf): array
    {
        $this->assertSame(1, preg_match('/\/MediaBox\s*\[\s*[0-9.]+\s+[0-9.]+\s+([0-9.]+)\s+([0-9.]+)\s*\]/', $pdf, $matches), 'PDF thiếu MediaBox.');

        return [(float) $matches[1], (float) $matches[2]];
    }

    private function decodedPdfText(string $pdf): string
    {
        $streams = '';
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }
                if ($decoded !== false && strlen($decoded) < 100000
                    && (str_contains($decoded, 'BT') || str_contains($decoded, 'TJ'))) {
                    $streams .= $decoded;
                }
            }
        }

        $text = '';
        if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $streams, $strings)) {
            foreach ($strings[1] as $string) {
                $bytes = preg_replace('/\\\\([()\\\\])/', '$1', $string);
                if (is_string($bytes) && str_contains($bytes, "\0")) {
                    $text .= mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                } elseif (is_string($bytes)) {
                    $text .= $bytes;
                }
                $text .= ' ';
            }
        }

        return $text;
    }

    private function exportSamples(int $invoiceId, array $pdfs): void
    {
        $dir = getenv('DATN_SAMPLE_DIR');
        if (! is_string($dir) || $dir === '' || ! is_dir($dir)) {
            return;
        }

        foreach ($pdfs as $format => $bytes) {
            file_put_contents(rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR."synthetic-invoice-{$invoiceId}-{$format}.pdf", $bytes);
        }
    }
}
