<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        body {
            font-family: 'Helvetica Neue', 'Helvetica', Helvetica, Arial, sans-serif;
            color: #555;
            font-size: 14px;
            line-height: 24px;
        }
        .invoice-box {
            max-width: 800px;
            margin: auto;
            padding: 30px;
            border: 1px solid #eee;
            box-shadow: 0 0 10px rgba(0, 0, 0, .15);
        }
        .invoice-box table {
            width: 100%;
            line-height: inherit;
            text-align: left;
            border-collapse: collapse;
        }
        .invoice-box table td {
            padding: 5px;
            vertical-align: top;
        }
        .invoice-box table tr td:nth-child(2) {
            text-align: right;
        }
        .invoice-box table tr.top table td {
            padding-bottom: 20px;
        }
        .invoice-box table tr.top table td.title {
            font-size: 45px;
            line-height: 45px;
            color: #333;
        }
        .invoice-box table tr.information table td {
            padding-bottom: 40px;
        }
        .invoice-box table tr.heading td {
            background: #eee;
            border-bottom: 1px solid #ddd;
            font-weight: bold;
        }
        .invoice-box table tr.details td {
            padding-bottom: 20px;
        }
        .invoice-box table tr.item td{
            border-bottom: 1px solid #eee;
        }
        .invoice-box table tr.item.last td {
            border-bottom: none;
        }
        .invoice-box table tr.total td:nth-child(2) {
            border-top: 2px solid #eee;
            font-weight: bold;
        }
        .status-paid { color: green; font-weight: bold; }
        .status-pending { color: orange; font-weight: bold; }
        .status-failed { color: red; font-weight: bold; }
    </style>
</head>
<body>
    <div class="invoice-box">
        <table cellpadding="0" cellspacing="0">
            <tr class="top">
                <td colspan="2">
                    <table>
                        <tr>
                            <td class="title">
                                <h2>SaaS Platform</h2>
                            </td>
                            <td>
                                Invoice #: {{ $invoice->invoice_number }}<br>
                                Created: {{ $invoice->created_at->format('F d, Y') }}<br>
                                Status: <span class="status-{{ strtolower($invoice->status) }}">{{ strtoupper($invoice->status) }}</span>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
            <tr class="information">
                <td colspan="2">
                    <table>
                        <tr>
                            <td>
                                <strong>Billed To:</strong><br>
                                Tenant ID: {{ $invoice->tenant->id ?? 'N/A' }}<br>
                                Domain: {{ $invoice->tenant->domains->first()->domain ?? 'N/A' }}
                            </td>
                            <td>
                                <strong>Payment Info:</strong><br>
                                Method: {{ $invoice->payment_method ?? 'N/A' }}<br>
                                Transaction ID: {{ $invoice->transaction_id ?? 'N/A' }}<br>
                                Paid At: {{ $invoice->paid_at ? $invoice->paid_at->format('F d, Y H:i:s') : 'N/A' }}
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
            <tr class="heading">
                <td>Description</td>
                <td>Amount</td>
            </tr>
            <tr class="item">
                <td>
                    Plan: {{ $invoice->plan->name ?? 'N/A' }} Subscription<br>
                    <small>Billing Period: {{ $invoice->billing_start ? $invoice->billing_start->format('M d, Y') : 'N/A' }} - {{ $invoice->billing_end ? $invoice->billing_end->format('M d, Y') : 'N/A' }}</small>
                </td>
                <td>${{ number_format($invoice->amount, 2) }}</td>
            </tr>
            <tr class="total">
                <td></td>
                <td>Total: ${{ number_format($invoice->amount, 2) }}</td>
            </tr>
        </table>

        @if($invoice->notes)
        <div style="margin-top: 40px;">
            <h4>Notes:</h4>
            <p>{{ $invoice->notes }}</p>
        </div>
        @endif
    </div>
</body>
</html>