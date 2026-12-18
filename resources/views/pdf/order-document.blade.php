<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $invoice->invoice_number }}</title>
    <style>
        @page {
            @if($format === 'K80')
            margin: 3mm;
            @else
            margin: 12mm;
            @endif
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            color: #111827;
            font-size: 12px;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        .sheet {
            width: 100%;
        }
        .format-a4 {
            max-width: 180mm;
            margin: 0 auto;
            padding: 8mm;
        }
        .format-k80 {
            width: 74mm;
            margin: 0 auto;
            font-size: 9px;
            line-height: 1.35;
        }
        .format-k80 table {
            font-size: 8.5px;
        }
        .sandbox-banner,
        .void-banner {
            margin-bottom: 8px;
            padding: 6px 8px;
            border: 1px dashed #b45309;
            background: #fffbeb;
            color: #92400e;
            font-weight: bold;
            text-align: center;
        }
        .void-banner {
            border-color: #b91c1c;
            background: #fef2f2;
            color: #991b1b;
        }
        header {
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .seller {
            font-size: 15px;
            font-weight: bold;
        }
        .doc-title {
            margin-top: 4px;
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .meta {
            margin-top: 6px;
            color: #374151;
        }
        .section {
            margin-top: 10px;
        }
        .section-title {
            font-weight: bold;
            margin-bottom: 4px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border-bottom: 1px solid #e5e7eb;
            padding: 4px 3px;
            vertical-align: top;
            text-align: left;
        }
        th:last-child, td:last-child {
            text-align: right;
        }
        th:nth-child(3), td:nth-child(3),
        th:nth-child(4), td:nth-child(4),
        th:nth-child(5), td:nth-child(5) {
            text-align: right;
            white-space: nowrap;
        }
        .muted {
            color: #6b7280;
        }
        .totals {
            margin-top: 10px;
            margin-left: auto;
            width: 65%;
        }
        .format-k80 .totals {
            width: 100%;
        }
        .totals div {
            display: flex;
            justify-content: space-between;
            padding: 2px 0;
        }
        .totals .grand,
        .totals .outstanding {
            border-top: 1px solid #111827;
            font-weight: bold;
            margin-top: 3px;
            padding-top: 4px;
        }
        .payment-box {
            margin-top: 10px;
            padding: 6px 8px;
            background: #f3f4f6;
        }
        footer {
            margin-top: 12px;
            border-top: 1px solid #d1d5db;
            padding-top: 6px;
            color: #374151;
        }
        .format-k80 .doc-title {
            font-size: 11px;
        }
        .format-k80 .seller {
            font-size: 12px;
        }
    </style>
</head>
<body class="format-{{ strtolower($format) }} {{ $isHtml ? 'screen' : 'pdf' }}">
@php
    $snapshot = $snapshot ?? [];
    $orderData = $snapshot['order'] ?? [];
    $seller = $snapshot['seller'] ?? [];
    $totals = $snapshot['totals'] ?? [];
    $payment = $snapshot['payment'] ?? [];
    $items = $snapshot['items'] ?? [];
    $sandbox = (bool) ($snapshot['sandbox'] ?? false);
    $customer = $orderData['customer'] ?? [];
    $address = $customer['shipping_address'] ?? null;
    if (is_array($address)) {
        $address = implode(', ', array_filter(array_map(
            fn ($value) => is_scalar($value) ? trim((string) $value) : '',
            $address,
        ), fn ($value) => $value !== ''));
    }
    $money = fn ($value) => number_format((int) $value, 0, ',', '.') . ' đ';
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y H:i') : '—';
    $methods = [
        'cod' => 'Thanh toán khi nhận hàng (COD)',
        'banking' => 'Chuyển khoản ngân hàng',
        'vnpay' => 'VNPay',
    ];
    $methodLabel = $methods[$orderData['payment_method'] ?? ($payment['method'] ?? '')] ?? strtoupper((string) ($orderData['payment_method'] ?? ($payment['method'] ?? '—')));
@endphp
<div class="sheet">
    @if($sandbox)
        <div class="sandbox-banner">BẢN MÔ PHỎNG SANDBOX — KHÔNG PHẢI CHỨNG TỪ THU TIỀN THẬT</div>
    @endif
    @if($isVoid)
        <div class="void-banner">ĐÃ HỦY — Lý do: {{ $invoice->void_reason ?: 'Không có' }}</div>
    @endif

    <header>
        <div class="seller">{{ $seller['name'] ?? 'Cửa hàng' }}</div>
        <div class="doc-title">{{ $title }}</div>
        <div class="meta">
            <div>Số hóa đơn: <strong>{{ $invoice->invoice_number }}</strong></div>
            <div>Ngày phát hành: {{ $date($invoice->issued_at?->toIso8601String()) }}</div>
            <div>Đơn hàng: <strong>{{ $orderData['order_number'] ?? $invoice->order_id }}</strong> · Ngày đặt: {{ $date($orderData['created_at'] ?? null) }}</div>
            <div>Phương thức thanh toán: {{ $methodLabel }}</div>
        </div>
    </header>

    <section class="section">
        <div class="section-title">Khách hàng</div>
        <div>Họ tên: {{ $customer['name'] ?? 'Khách lẻ' }}</div>
        <div>Điện thoại: {{ $customer['phone'] ?? '—' }}</div>
        @if(!empty($customer['email']))
            <div>Email: {{ $customer['email'] }}</div>
        @endif
        <div>Địa chỉ giao hàng: {{ $address ?: '—' }}</div>
    </section>

    <table class="section">
        <thead>
        <tr>
            <th>#</th>
            <th>Sản phẩm</th>
            <th>SL</th>
            <th>Đơn giá</th>
            <th>Giảm</th>
            <th>Thành tiền</th>
        </tr>
        </thead>
        <tbody>
        @forelse($items as $index => $item)
            <tr>
                <td>{{ $index + 1 }}</td>
                <td>
                    <div>{{ $item['product_name'] ?? 'Sản phẩm' }}</div>
                    @if(!empty($item['variant_title']))
                        <div class="muted">Phân loại: {{ $item['variant_title'] }}</div>
                    @endif
                    @if(!empty($item['sku']))
                        <div class="muted">SKU: {{ $item['sku'] }}</div>
                    @endif
                </td>
                <td>{{ (int) ($item['quantity'] ?? 0) }}</td>
                <td>{{ $money($item['unit_price_dong'] ?? 0) }}</td>
                <td>{{ $money($item['discount_dong'] ?? 0) }}</td>
                <td>{{ $money($item['line_net_dong'] ?? ($item['line_total_dong'] ?? 0)) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="6">Không có sản phẩm.</td>
            </tr>
        @endforelse
        </tbody>
    </table>

    <div class="totals section">
        <div><span>Tạm tính</span><span>{{ $money($totals['subtotal_dong'] ?? 0) }}</span></div>
        <div><span>Giảm giá</span><span>-{{ $money($totals['discount_dong'] ?? 0) }}</span></div>
        <div><span>Phí giao hàng</span><span>{{ $money($totals['shipping_dong'] ?? 0) }}</span></div>
        <div><span>Thuế</span><span>{{ $money($totals['tax_dong'] ?? 0) }}</span></div>
        <div class="grand"><span>Tổng cộng</span><span>{{ $money($totals['grand_total_dong'] ?? 0) }}</span></div>
        <div><span>Đã thu</span><span>{{ $money($totals['paid_dong'] ?? 0) }}</span></div>
        <div class="outstanding"><span>Còn phải thu</span><span>{{ $money($totals['outstanding_dong'] ?? 0) }}</span></div>
    </div>

    @if(!empty($payment['account_number_masked']))
        <section class="payment-box">
            <div class="section-title">Thông tin nhận tiền</div>
            <div>{{ $payment['bank_name'] ?? '' }} · TK: {{ $payment['account_number_masked'] }} · Chủ TK: {{ $payment['account_holder'] ?? '—' }}</div>
            @if(!empty($payment['paid_at']))
                <div>Đã thanh toán lúc: {{ $date($payment['paid_at']) }}</div>
            @endif
            @if(!empty($payment['transaction_reference_masked']))
                <div>Mã giao dịch: {{ $payment['transaction_reference_masked'] }}</div>
            @endif
        </section>
    @elseif(!empty($payment['transaction_reference_masked']))
        <section class="payment-box">
            <div>Mã giao dịch: {{ $payment['transaction_reference_masked'] }}</div>
        </section>
    @endif

    <footer>
        @if($isReceipt)
            <div>Cảm ơn quý khách. Biên nhận xác nhận đơn hàng đã được thanh toán đầy đủ.</div>
        @else
            <div>Phiếu bán hàng cho đơn chưa thanh toán đầy đủ — còn phải thu {{ $money($totals['outstanding_dong'] ?? 0) }}.</div>
        @endif
        @if($isVoid)
            <div>Chứng từ đã hủy, không còn giá trị sử dụng.</div>
        @endif
    </footer>
</div>
</body>
</html>
