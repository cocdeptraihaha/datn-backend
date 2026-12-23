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
        @if($isHtml)
        @page {
            @if($format === 'K80')
            size: 80mm 200mm;
            @else
            size: A4;
            @endif
        }
        @endif
        body {
            font-family: 'DejaVu Sans', sans-serif;
            color: #102a43;
            font-size: 12px;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        .sheet {
            width: 100%;
        }
        .format-a4 {
            width: 100%;
            margin: 0;
            padding: 0;
        }
        .format-k80 {
            width: 74mm;
            font-size: 9px;
            line-height: 1.35;
            color: #000;
        }
        body.format-a4.screen,
        body.format-k80.screen {
            background: #e9eef2;
        }
        body.format-a4.screen .sheet {
            width: 210mm;
            max-width: 100%;
            box-sizing: border-box;
            margin: 12px auto;
            padding: 12mm;
            background: #fff;
            box-shadow: 0 1px 6px rgba(15, 42, 67, 0.15);
        }
        body.format-k80.screen {
            width: auto;
        }
        body.format-k80.screen .sheet {
            width: 80mm;
            box-sizing: border-box;
            margin: 12px auto;
            padding: 3mm;
            background: #fff;
            box-shadow: 0 1px 6px rgba(15, 42, 67, 0.15);
        }
        @media print {
            body.format-a4.screen,
            body.format-k80.screen {
                background: #fff;
            }
            body.format-k80.screen {
                width: 74mm;
            }
            body.format-a4.screen .sheet,
            body.format-k80.screen .sheet {
                width: 100%;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
        .sandbox-banner,
        .void-banner {
            margin-bottom: 10px;
            padding: 6px 8px;
            border: 1px dashed #b45309;
            background: #fffaf0;
            color: #8a4b08;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.3px;
            text-align: center;
            page-break-inside: avoid;
        }
        .void-banner {
            border-color: #b91c1c;
            background: #fef2f2;
            color: #991b1b;
        }
        header {
            border-bottom: 2px solid #102a43;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .seller {
            font-size: 16px;
            font-weight: bold;
            color: #102a43;
            line-height: 1.25;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .doc-title {
            margin-top: 4px;
            font-size: 14px;
            font-weight: bold;
            color: #0f766e;
            letter-spacing: 0.4px;
            line-height: 1.3;
            text-transform: uppercase;
        }
        .meta {
            margin-top: 8px;
            color: #334e68;
            font-size: 10.5px;
            line-height: 1.5;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .meta-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-grid td {
            border: 0;
            padding: 1px 8px 1px 0;
            text-align: left;
            vertical-align: top;
        }
        .meta strong {
            color: #102a43;
        }
        .section {
            margin-top: 12px;
        }
        .section-title {
            margin-bottom: 5px;
            padding-bottom: 2px;
            border-bottom: 1px solid #cfd8e3;
            color: #0f766e;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .customer-line {
            line-height: 1.5;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border-bottom: 1px solid #dce3ea;
            padding: 5px 6px;
            vertical-align: top;
            text-align: left;
        }
        th {
            background: #102a43;
            color: #fff;
            border-bottom: 0;
            font-size: 9.5px;
            letter-spacing: 0.2px;
            text-transform: uppercase;
        }
        thead {
            display: table-header-group;
        }
        tr {
            page-break-inside: avoid;
        }
        .items-a4 td {
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .items-a4 th:nth-child(3), .items-a4 td:nth-child(3),
        .items-a4 th:nth-child(4), .items-a4 td:nth-child(4),
        .items-a4 th:nth-child(5), .items-a4 td:nth-child(5),
        .items-a4 th:nth-child(6), .items-a4 td:nth-child(6) {
            text-align: right;
            white-space: nowrap;
        }
        .item-name {
            color: #102a43;
            font-weight: bold;
        }
        .muted {
            color: #486581;
            font-size: 10px;
        }
        .sku {
            word-break: break-all;
        }
        .totals {
            margin-top: 12px;
            margin-left: auto;
            width: 66%;
            page-break-inside: avoid;
        }
        .totals td {
            border-bottom: 1px solid #e3e9ef;
            padding: 3px 8px;
        }
        .totals .t-label {
            color: #486581;
        }
        .totals .t-amount {
            text-align: right;
            white-space: nowrap;
            color: #102a43;
        }
        .totals .grand td {
            background: #102a43;
            color: #fff;
            border-bottom: 0;
            font-size: 13px;
            font-weight: bold;
            padding: 6px 8px;
            white-space: nowrap;
        }
        .totals .outstanding td {
            border-top: 1px solid #102a43;
            border-bottom: 2px solid #102a43;
            color: #102a43;
            font-weight: bold;
        }
        .payment-box {
            margin-top: 12px;
            padding: 8px 10px;
            border-left: 3px solid #0f766e;
            background: #f1f7f6;
            font-size: 10.5px;
            line-height: 1.5;
            page-break-inside: avoid;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        footer {
            margin-top: 14px;
            border-top: 1px solid #cfd8e3;
            padding-top: 6px;
            color: #486581;
            font-size: 10px;
            line-height: 1.45;
            page-break-inside: avoid;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .format-k80 .sandbox-banner,
        .format-k80 .void-banner {
            margin-bottom: 5px;
            padding: 3px 4px;
            border: 1px solid #000;
            background: #fff;
            color: #000;
            font-size: 8px;
            letter-spacing: 0;
        }
        .format-k80 header {
            border-bottom: 1px solid #000;
            padding-bottom: 5px;
            margin-bottom: 6px;
        }
        .format-k80 .seller {
            font-size: 12px;
        }
        .format-k80 .doc-title {
            margin-top: 2px;
            font-size: 10px;
            color: #000;
            letter-spacing: 0;
        }
        .format-k80 .meta {
            margin-top: 4px;
            color: #111;
            font-size: 8.5px;
            line-height: 1.4;
        }
        .format-k80 .meta strong {
            color: #000;
        }
        .format-k80 .section {
            margin-top: 6px;
        }
        .format-k80 .section-title {
            margin-bottom: 3px;
            padding-bottom: 1px;
            border-bottom: 1px solid #000;
            color: #000;
            font-size: 8.5px;
            letter-spacing: 0;
        }
        .format-k80 .customer-line {
            line-height: 1.4;
        }
        .format-k80 .k-item {
            border-bottom: 1px dashed #000;
            page-break-inside: avoid;
        }
        .format-k80 .k-item td {
            border: 0;
            padding: 3px 0;
        }
        .format-k80 .k-item-name {
            font-weight: bold;
            color: #000;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .format-k80 .k-item-meta {
            color: #222;
            font-size: 8px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .format-k80 .k-sku {
            word-break: break-all;
        }
        .format-k80 .k-item-price {
            margin-top: 2px;
        }
        .format-k80 .k-item-price td {
            border: 0;
            padding: 0;
            font-size: 8.5px;
        }
        .format-k80 .k-price-detail {
            color: #111;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .format-k80 .k-price-net {
            width: 30%;
            text-align: right;
            white-space: nowrap;
            font-weight: bold;
            color: #000;
        }
        .format-k80 .k-empty {
            padding: 3px 0;
        }
        .format-k80 .totals {
            width: 100%;
            margin-top: 6px;
        }
        .format-k80 .totals td {
            border-bottom: 0;
            padding: 1px 0;
            color: #000;
        }
        .format-k80 .totals .grand td {
            background: #fff;
            color: #000;
            border-top: 2px solid #000;
            border-bottom: 2px solid #000;
            font-size: 10.5px;
            padding: 3px 0;
        }
        .format-k80 .totals .outstanding td {
            border-top: 1px solid #000;
            border-bottom: 1px solid #000;
            color: #000;
        }
        .format-k80 .payment-box {
            margin-top: 6px;
            padding: 4px 0;
            border-left: 0;
            border-top: 1px dashed #000;
            background: #fff;
            font-size: 8.5px;
            line-height: 1.4;
        }
        .format-k80 footer {
            margin-top: 6px;
            border-top: 1px dashed #000;
            padding-top: 4px;
            color: #111;
            font-size: 8px;
            line-height: 1.4;
        }
        .closing-block {
            width: 100%;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        @if($isHtml)
        @media print {
            body.format-a4.screen th {
                background: #fff;
                color: #102a43;
                border-bottom: 1px solid #102a43;
            }
            body.format-a4.screen .totals .grand td {
                background: #fff;
                color: #102a43;
                border-top: 2px solid #102a43;
                border-bottom: 2px solid #102a43;
            }
        }
        @endif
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
    $isK80 = strtoupper((string) $format) === 'K80';
    $customer = $orderData['customer'] ?? [];
    $address = $customer['shipping_address'] ?? null;
    if (is_array($address)) {
        $isList = $address === [] || array_keys($address) === range(0, count($address) - 1);
        if ($isList) {
            $address = implode(', ', array_filter(array_map(
                fn ($value) => is_scalar($value) ? trim((string) $value) : '',
                $address,
            ), fn ($value) => $value !== ''));
        } else {
            $addressValues = array_map(
                fn ($value) => is_scalar($value) ? trim((string) $value) : '',
                $address,
            );
            $pickAddress = function (array $keys) use ($addressValues): string {
                foreach ($keys as $key) {
                    if (($addressValues[$key] ?? '') !== '') {
                        return $addressValues[$key];
                    }
                }
                return '';
            };
            $address = implode(', ', array_filter([
                $pickAddress(['address', 'street']),
                $pickAddress(['ward']),
                $pickAddress(['district']),
                $pickAddress(['city', 'province']),
                $pickAddress(['postal_code']),
                $pickAddress(['country']),
            ], fn ($value) => $value !== ''));
        }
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
            @if($isK80)
                <div>Số hóa đơn: <strong>{{ $invoice->invoice_number }}</strong></div>
                <div>Ngày phát hành: {{ $date($invoice->issued_at?->toIso8601String()) }}</div>
                <div>Đơn hàng: <strong>{{ $orderData['order_number'] ?? $invoice->order_id }}</strong> · Ngày đặt: {{ $date($orderData['created_at'] ?? null) }}</div>
                <div>Phương thức thanh toán: {{ $methodLabel }}</div>
            @else
                <table class="meta-grid">
                    <tr>
                        <td>Số hóa đơn: <strong>{{ $invoice->invoice_number }}</strong></td>
                        <td>Đơn hàng: <strong>{{ $orderData['order_number'] ?? $invoice->order_id }}</strong> · Ngày đặt: {{ $date($orderData['created_at'] ?? null) }}</td>
                    </tr>
                    <tr>
                        <td>Ngày phát hành: {{ $date($invoice->issued_at?->toIso8601String()) }}</td>
                        <td>Phương thức thanh toán: {{ $methodLabel }}</td>
                    </tr>
                </table>
            @endif
        </div>
    </header>
    <section class="section">
        <div class="section-title">Khách hàng</div>
        <div class="customer-line">Họ tên: {{ $customer['name'] ?? 'Khách lẻ' }}</div>
        <div class="customer-line">Điện thoại: {{ $customer['phone'] ?? '—' }}</div>
        @if(!empty($customer['email']))
            <div class="customer-line">Email: {{ $customer['email'] }}</div>
        @endif
        <div class="customer-line">Địa chỉ giao hàng: {{ $address ?: '—' }}</div>
    </section>
    @if($isK80)
        <section class="section">
            <div class="section-title">Sản phẩm</div>
            @forelse($items as $index => $item)
                <table class="k-item">
                    <tr>
                        <td>
                            <div class="k-item-name">{{ $index + 1 }}. {{ $item['product_name'] ?? 'Sản phẩm' }}</div>
                            @if(!empty($item['variant_title']))
                                <div class="k-item-meta">Phân loại: {{ $item['variant_title'] }}</div>
                            @endif
                            @if(!empty($item['sku']))
                                <div class="k-item-meta k-sku">SKU: {{ $item['sku'] }}</div>
                            @endif
                            <table class="k-item-price">
                                <tr>
                                    <td class="k-price-detail">SL {{ (int) ($item['quantity'] ?? 0) }} × {{ $money($item['unit_price_dong'] ?? 0) }} · Giảm {{ $money($item['discount_dong'] ?? 0) }}</td>
                                    <td class="k-price-net">{{ $money($item['line_net_dong'] ?? ($item['line_total_dong'] ?? 0)) }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            @empty
                <div class="k-empty">Không có sản phẩm.</div>
            @endforelse
        </section>
    @else
        <table class="section items-a4">
            <colgroup>
                <col style="width: 6%;">
                <col style="width: 40%;">
                <col style="width: 8%;">
                <col style="width: 15%;">
                <col style="width: 13%;">
                <col style="width: 18%;">
            </colgroup>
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
                        <div class="item-name">{{ $item['product_name'] ?? 'Sản phẩm' }}</div>
                        @if(!empty($item['variant_title']))
                            <div class="muted">Phân loại: {{ $item['variant_title'] }}</div>
                        @endif
                        @if(!empty($item['sku']))
                            <div class="muted sku">SKU: {{ $item['sku'] }}</div>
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
    @endif
    <div class="closing-block">
    <table class="totals section">
        <tr><td class="t-label">Tạm tính</td><td class="t-amount">{{ $money($totals['subtotal_dong'] ?? 0) }}</td></tr>
        <tr><td class="t-label">Giảm giá</td><td class="t-amount">{{ $money(-(int) ($totals['discount_dong'] ?? 0)) }}</td></tr>
        <tr><td class="t-label">Phí giao hàng</td><td class="t-amount">{{ $money($totals['shipping_dong'] ?? 0) }}</td></tr>
        <tr><td class="t-label">Thuế</td><td class="t-amount">{{ $money($totals['tax_dong'] ?? 0) }}</td></tr>
        <tr class="grand"><td class="t-label">Tổng cộng</td><td class="t-amount">{{ $money($totals['grand_total_dong'] ?? 0) }}</td></tr>
        <tr><td class="t-label">Đã thu</td><td class="t-amount">{{ $money($totals['paid_dong'] ?? 0) }}</td></tr>
        <tr class="outstanding"><td class="t-label">Còn phải thu</td><td class="t-amount">{{ $money($totals['outstanding_dong'] ?? 0) }}</td></tr>
    </table>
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
</div>
</body>
</html>
