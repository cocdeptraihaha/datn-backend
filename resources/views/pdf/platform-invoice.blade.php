<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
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
        .sandbox-banner {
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
        .invoice-box {
            width: 100%;
        }
        .invoice-box table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }
        .invoice-box td {
            vertical-align: top;
        }
        .header-table {
            border-bottom: 2px solid #0f766e;
            margin-bottom: 16px;
        }
        .header-table td {
            padding: 0 0 12px;
            border: none;
        }
        .header-table td.title {
            width: 48%;
        }
        .title {
            font-size: 22px;
            line-height: 1.2;
            font-weight: bold;
            color: #1b2a41;
        }
        .meta {
            text-align: right;
            color: #5b6b82;
            font-size: 10px;
            line-height: 1.6;
        }
        .meta strong {
            color: #1b2a41;
        }
        .info-table td {
            width: 50%;
            padding: 0 6px 16px 0;
        }
        .box-title {
            font-size: 11px;
            font-weight: bold;
            color: #1b2a41;
            border-left: 3px solid #0f766e;
            padding-left: 7px;
            margin-bottom: 6px;
            page-break-after: avoid;
        }
        .box {
            border: 1px solid #d8dee9;
            background: #f6f8fa;
            padding: 9px 11px;
        }
        .items-table thead td {
            background: #1b2a41;
            color: #ffffff;
            font-weight: bold;
            font-size: 10px;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            padding: 6px 8px;
            border-bottom: 2px solid #0f766e;
        }
        .items-table tbody td {
            padding: 8px;
            border-bottom: 1px solid #e2e8f0;
        }
        .items-table td:last-child {
            text-align: right;
            white-space: nowrap;
            width: 34%;
        }
        .items-table td small,
        .muted {
            color: #5b6b82;
            font-size: 10px;
        }
        .total td {
            padding: 9px 8px;
            border-top: 2px solid #0f766e;
            background: #f0f5f8;
            font-size: 14px;
            font-weight: bold;
            color: #1b2a41;
        }
        .total td:last-child {
            text-align: right;
            white-space: nowrap;
        }
        .break {
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .notes {
            margin-top: 18px;
            page-break-inside: avoid;
        }
        .notes-box {
            border: 1px solid #d8dee9;
            background: #f6f8fa;
            padding: 9px 11px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .status-paid { color: #15803d; font-weight: bold; }
        .status-pending { color: #b45309; font-weight: bold; }
        .status-failed, .status-expired { color: #b91c1c; font-weight: bold; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    @php
        $currency = $invoice->currency ?: 'VND';
        $environment = $invoice->environment ?: 'sandbox';
        $tenant = $invoice->tenant;
        $domain = $tenant && $tenant->domains->first() ? $tenant->domains->first()->domain : 'N/A';
    @endphp
    <div class="invoice-box">
        @if($environment === 'sandbox')
            <div class="sandbox-banner">HÓA ĐƠN MÔ PHỎNG / SIMULATED SANDBOX — Không phải chứng từ thanh toán thật</div>
        @endif
        <table class="header-table">
            <tr>
                <td class="title">SaaS Platform</td>
                <td class="meta">
                    <div>Invoice #: <strong class="break">{{ $invoice->invoice_number }}</strong></div>
                    <div>Created: {{ $invoice->created_at->format('F d, Y') }}</div>
                    <div>Status: <span class="status-{{ strtolower($invoice->effectiveStatus()) }}">{{ strtoupper($invoice->effectiveStatus()) }}</span></div>
                </td>
            </tr>
        </table>

        <table class="info-table">
            <tr>
                <td>
                    <div class="box-title">Billed To</div>
                    <div class="box">
                        Tenant ID: <span class="break">{{ $tenant->id ?? 'N/A' }}</span><br>
                        Domain: <span class="break">{{ $domain }}</span>
                    </div>
                </td>
                <td>
                    <div class="box-title">Payment Info</div>
                    <div class="box">
                        Method: <span class="break">{{ $invoice->payment_method ?? 'N/A' }}</span><br>
                        Transaction ID: <span class="break">{{ $invoice->transaction_id ?? 'N/A' }}</span><br>
                        Paid At: {{ $invoice->paid_at ? $invoice->paid_at->format('F d, Y H:i:s') : 'N/A' }}<br>
                        Environment: {{ strtoupper($environment) }}
                    </div>
                </td>
            </tr>
        </table>

        <table class="items-table">
            <thead>
            <tr>
                <td>Description</td>
                <td>Amount</td>
            </tr>
            </thead>
            <tbody>
            <tr>
                <td>
                    Plan: {{ $invoice->plan->name ?? 'N/A' }} Subscription<br>
                    <small>Billing Period: {{ $invoice->billing_start ? $invoice->billing_start->format('M d, Y') : 'N/A' }} - {{ $invoice->billing_end ? $invoice->billing_end->format('M d, Y') : 'N/A' }}</small>
                </td>
                <td>{{ $currency }} {{ number_format((float) $invoice->amount, 2) }}</td>
            </tr>
            <tr class="total">
                <td>Total:</td>
                <td>{{ $currency }} {{ number_format((float) $invoice->amount, 2) }}</td>
            </tr>
            </tbody>
        </table>

        @if($invoice->notes)
        <div class="notes">
            <div class="box-title">Notes:</div>
            <div class="notes-box">{{ $invoice->notes }}</div>
        </div>
        @endif
    </div>
</body>
</html>