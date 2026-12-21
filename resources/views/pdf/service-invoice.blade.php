<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Hóa đơn dịch vụ {{ $invoice->invoice_number }}</title>
    <style>
        @page {
            margin: 14mm;
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            color: #1b2a41;
            font-size: 11px;
            line-height: 1.5;
            margin: 0;
            padding: 0;
        }
        .sandbox-badge {
            margin-bottom: 14px;
            padding: 8px 10px;
            border: 1.5px dashed #b45309;
            background: #fffbeb;
            color: #92400e;
            font-weight: bold;
            text-align: center;
            letter-spacing: 0.4px;
            page-break-inside: avoid;
        }
        header {
            border-bottom: 2px solid #0f766e;
            padding-bottom: 12px;
            margin-bottom: 16px;
        }
        .header-table td {
            vertical-align: top;
            border: none;
            padding: 0;
        }
        .header-table td:last-child {
            width: 48%;
        }
        .provider {
            font-size: 12px;
            font-weight: bold;
            color: #0f766e;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }
        h1 {
            margin: 4px 0 0;
            font-size: 22px;
            line-height: 1.2;
            color: #1b2a41;
        }
        h1, .section-title {
            page-break-after: avoid;
        }
        .meta {
            color: #5b6b82;
            font-size: 10px;
            line-height: 1.6;
            text-align: right;
        }
        .meta strong {
            color: #1b2a41;
        }
        .section {
            margin-top: 14px;
        }
        .section-title {
            font-size: 11px;
            font-weight: bold;
            color: #1b2a41;
            border-left: 3px solid #0f766e;
            padding-left: 7px;
            margin-bottom: 6px;
        }
        .box {
            border: 1px solid #d8dee9;
            background: #f6f8fa;
            padding: 9px 11px;
        }
        .box .muted {
            margin-top: 2px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 6px 8px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: top;
        }
        .info-table th {
            width: 26%;
            font-weight: normal;
            color: #5b6b82;
            background: #f6f8fa;
            border-right: 1px solid #e2e8f0;
        }
        tr {
            page-break-inside: avoid;
        }
        .items-table thead th {
            background: #1b2a41;
            color: #ffffff;
            font-size: 10px;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            border-bottom: 2px solid #0f766e;
            padding: 6px 8px;
        }
        .items-table th:last-child,
        .items-table td:last-child {
            text-align: right;
            white-space: nowrap;
            width: 34%;
        }
        .totals {
            width: 62%;
            margin-left: auto;
            margin-top: 10px;
            page-break-inside: avoid;
        }
        .totals td {
            padding: 4px 0;
            border: none;
        }
        .totals td:last-child {
            text-align: right;
            white-space: nowrap;
            font-weight: bold;
        }
        .totals .grand td {
            border-top: 2px solid #0f766e;
            padding-top: 7px;
            font-size: 14px;
            font-weight: bold;
            color: #1b2a41;
        }
        .muted {
            color: #5b6b82;
        }
        .break {
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        footer {
            margin-top: 20px;
            border-top: 1px solid #d8dee9;
            padding-top: 8px;
            color: #5b6b82;
            font-size: 9px;
            line-height: 1.5;
            page-break-inside: avoid;
        }
    </style>
</head>
<body>
@php
    $currency = strtoupper((string) ($invoice->currency ?: 'VND'));
    $environment = $invoice->environment ?: 'sandbox';
    $tenant = $invoice->tenant;
    $shopName = trim((string) ($tenant?->store_name ?? '')) ?: (string) ($tenant?->id ?? '—');
    $plan = $invoice->plan;
    $planName = $plan?->name ?? '—';
    $interval = $plan?->interval === 'year' ? 'Theo năm' : 'Theo tháng';
    $subtotal = $invoice->subtotal === null ? $invoice->amount : $invoice->subtotal;
    $money = function ($value) use ($currency) {
        $value = (float) $value;
        $formatted = abs($value - round($value)) < 0.00001
            ? number_format($value, 0, ',', '.')
            : number_format($value, 2, ',', '.');

        return $formatted.' '.$currency;
    };
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y') : '—';
    $dateTime = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y H:i') : '—';
@endphp
<div class="sandbox-badge">SANDBOX — BẢN MÔ PHỎNG, KHÔNG PHẢI CHỨNG TỪ THU TIỀN THẬT</div>
<header>
    <table class="header-table">
        <tr>
            <td>
                <div class="provider">{{ config('app.name') ?: 'Tenantify' }}</div>
                <h1>Hóa đơn dịch vụ</h1>
            </td>
            <td class="meta">
                <div>Số hoá đơn: <strong class="break">{{ $invoice->invoice_number }}</strong></div>
                <div>Ngày phát hành: {{ $dateTime($invoice->created_at) }}</div>
                <div>Ngày thanh toán: {{ $dateTime($invoice->paid_at) }}</div>
                <div>Môi trường: {{ strtoupper($environment) }}</div>
            </td>
        </tr>
    </table>
</header>

<div class="section">
    <div class="section-title">Cửa hàng / khách hàng</div>
    <div class="box">
        <div><strong>{{ $shopName }}</strong></div>
        <div class="muted break">Mã cửa hàng: {{ $tenant?->id ?? '—' }}</div>
        @if($tenant?->preferredDomain())
            <div class="muted break">Tên miền: {{ $tenant->preferredDomain()->domain }}</div>
        @endif
    </div>
</div>

<div class="section">
    <div class="section-title">Thông tin dịch vụ</div>
    <table class="info-table">
        <tbody>
        <tr>
            <th>Gói dịch vụ</th>
            <td><strong>{{ $planName }}</strong> <span class="muted">— Chu kỳ: {{ $interval }}</span></td>
        </tr>
        <tr>
            <th>Thời gian sử dụng</th>
            <td>{{ $date($invoice->billing_start) }} — {{ $date($invoice->billing_end) }}</td>
        </tr>
        <tr>
            <th>Phương thức thanh toán</th>
            <td class="break">{{ $invoice->payment_method ?? '—' }}</td>
        </tr>
        <tr>
            <th>Mã tham chiếu</th>
            <td class="break">{{ $invoice->transaction_id ?? '—' }}</td>
        </tr>
        </tbody>
    </table>
</div>

<div class="section">
    <div class="section-title">Chi phí dịch vụ</div>
    <table class="items-table">
        <thead>
        <tr>
            <th>Nội dung</th>
            <th>Thành tiền</th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td>Gói {{ $planName }} ({{ $date($invoice->billing_start) }} — {{ $date($invoice->billing_end) }})</td>
            <td>{{ $money($subtotal) }}</td>
        </tr>
        <tr>
            <td>
                Giảm giá
                @if($invoice->coupon_code)
                    <span class="muted">(mã {{ $invoice->coupon_code }})</span>
                @endif
            </td>
            <td>@if((float) $invoice->discount_amount > 0)-@endif{{ $money($invoice->discount_amount) }}</td>
        </tr>
        </tbody>
    </table>

    <table class="totals">
        <tbody>
        <tr><td>Tạm tính</td><td>{{ $money($subtotal) }}</td></tr>
        <tr><td>Giảm giá</td><td>@if((float) $invoice->discount_amount > 0)-@endif{{ $money($invoice->discount_amount) }}</td></tr>
        <tr class="grand"><td>Tổng cộng</td><td>{{ $money($invoice->amount) }}</td></tr>
        @if((float) $invoice->refunded_amount > 0)
            <tr><td>Đã hoàn phí</td><td>{{ $money($invoice->refunded_amount) }}</td></tr>
        @endif
        </tbody>
    </table>
</div>

@if($invoice->notes)
    <div class="section">
        <div class="section-title">Ghi chú</div>
        <div class="box break">{{ $invoice->notes }}</div>
    </div>
@endif

<footer>
    <div>Hoá đơn dịch vụ nội bộ cho môi trường sandbox. Không phải hoá đơn giá trị gia tăng; không có giá trị kê khai hoặc khấu trừ thuế.</div>
</footer>
</body>
</html>
