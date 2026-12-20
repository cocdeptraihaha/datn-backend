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
            color: #111827;
            font-size: 12px;
            line-height: 1.5;
            margin: 0;
            padding: 0;
        }
        .sandbox-badge {
            margin-bottom: 12px;
            padding: 8px 10px;
            border: 1.5px dashed #b45309;
            background: #fffbeb;
            color: #92400e;
            font-weight: bold;
            text-align: center;
            letter-spacing: 0.5px;
        }
        header {
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 10px;
            margin-bottom: 12px;
        }
        .provider {
            font-size: 15px;
            font-weight: bold;
            color: #374151;
        }
        h1 {
            margin: 6px 0 4px;
            font-size: 20px;
            color: #111827;
        }
        .meta {
            color: #374151;
            margin-top: 4px;
        }
        .section {
            margin-top: 12px;
        }
        .section-title {
            font-weight: bold;
            margin-bottom: 4px;
            color: #111827;
        }
        .box {
            border: 1px solid #e5e7eb;
            padding: 8px 10px;
            background: #f9fafb;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 6px 4px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            vertical-align: top;
        }
        th:last-child, td:last-child {
            text-align: right;
            white-space: nowrap;
        }
        .totals {
            margin-top: 10px;
            margin-left: auto;
            width: 62%;
        }
        .totals div {
            display: flex;
            justify-content: space-between;
            padding: 3px 0;
        }
        .totals .grand {
            border-top: 1px solid #111827;
            margin-top: 4px;
            padding-top: 5px;
            font-weight: bold;
            font-size: 13px;
        }
        .muted {
            color: #6b7280;
        }
        footer {
            margin-top: 18px;
            border-top: 1px solid #d1d5db;
            padding-top: 8px;
            color: #4b5563;
            font-size: 10px;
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
    <div class="provider">{{ config('app.name') ?: 'Tenantify' }}</div>
    <h1>Hóa đơn dịch vụ</h1>
    <div class="meta">
        <div>Số hoá đơn: <strong>{{ $invoice->invoice_number }}</strong></div>
        <div>Ngày phát hành: {{ $dateTime($invoice->created_at) }}</div>
        <div>Ngày thanh toán: {{ $dateTime($invoice->paid_at) }}</div>
        <div>Môi trường: {{ strtoupper($environment) }}</div>
    </div>
</header>

<div class="section">
    <div class="section-title">Cửa hàng / khách hàng</div>
    <div class="box">
        <div><strong>{{ $shopName }}</strong></div>
        <div class="muted">Mã cửa hàng: {{ $tenant?->id ?? '—' }}</div>
        @if($tenant?->preferredDomain())
            <div class="muted">Tên miền: {{ $tenant->preferredDomain()->domain }}</div>
        @endif
    </div>
</div>

<div class="section">
    <div class="section-title">Thông tin dịch vụ</div>
    <table>
        <tbody>
        <tr>
            <td>
                <div><strong>Gói dịch vụ:</strong> {{ $planName }}</div>
                <div class="muted">Chu kỳ: {{ $interval }}</div>
            </td>
            <td>
                <div><strong>Thời gian sử dụng:</strong></div>
                <div>{{ $date($invoice->billing_start) }} — {{ $date($invoice->billing_end) }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div><strong>Phương thức thanh toán:</strong> {{ $invoice->payment_method ?? '—' }}</div>
            </td>
            <td>
                <div><strong>Mã tham chiếu:</strong> {{ $invoice->transaction_id ?? '—' }}</div>
            </td>
        </tr>
        </tbody>
    </table>
</div>

<div class="section">
    <div class="section-title">Chi phí dịch vụ</div>
    <table>
        <thead>
        <tr>
            <th>Nội dung</th>
            <th>Thành tiền</th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td>
                Gói {{ $planName }} ({{ $date($invoice->billing_start) }} — {{ $date($invoice->billing_end) }})
            </td>
            <td>{{ $money($subtotal) }}</td>
        </tr>
        <tr>
            <td>
                Giảm giá
                @if($invoice->coupon_code)
                    <span class="muted">(mã {{ $invoice->coupon_code }})</span>
                @endif
            </td>
            <td>-{{ $money($invoice->discount_amount) }}</td>
        </tr>
        </tbody>
    </table>

    <div class="totals">
        <div><span>Tạm tính</span><span>{{ $money($subtotal) }}</span></div>
        <div><span>Giảm giá</span><span>-{{ $money($invoice->discount_amount) }}</span></div>
        <div class="grand"><span>Tổng cộng</span><span>{{ $money($invoice->amount) }}</span></div>
        @if((float) $invoice->refunded_amount > 0)
            <div><span>Đã hoàn phí</span><span>{{ $money($invoice->refunded_amount) }}</span></div>
        @endif
    </div>
</div>

@if($invoice->notes)
    <div class="section">
        <div class="section-title">Ghi chú</div>
        <div class="box">{{ $invoice->notes }}</div>
    </div>
@endif

<footer>
    <div>Hoá đơn dịch vụ nội bộ cho môi trường sandbox. Không phải hoá đơn giá trị gia tăng; không có giá trị kê khai hoặc khấu trừ thuế.</div>
</footer>
</body>
</html>
