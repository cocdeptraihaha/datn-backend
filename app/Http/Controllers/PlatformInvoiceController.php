<?php

namespace App\Http\Controllers;

use App\Models\PlatformInvoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PlatformInvoiceController extends Controller
{
    public function downloadPdf(PlatformInvoice $invoice)
    {
        $pdf = Pdf::loadView('pdf.platform-invoice', ['invoice' => $invoice]);
        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }
}
