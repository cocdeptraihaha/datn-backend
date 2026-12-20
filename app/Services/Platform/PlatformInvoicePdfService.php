<?php

namespace App\Services\Platform;

use App\Models\PlatformInvoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;

class PlatformInvoicePdfService
{
    public function render(PlatformInvoice $invoice): DomPdfDocument
    {
        $invoice->loadMissing(['tenant.domains', 'plan']);

        $pdf = Pdf::loadView('pdf.service-invoice', ['invoice' => $invoice]);
        $pdf->setOption('isRemoteEnabled', false);
        $pdf->setOption('isPhpEnabled', false);
        $pdf->setOption('defaultFont', 'DejaVu Sans');
        $pdf->setPaper('A4', 'portrait');

        return $pdf;
    }

    public function filename(PlatformInvoice $invoice): string
    {
        $number = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->invoice_number) ?: 'invoice-'.$invoice->id;

        return 'hoa-don-dich-vu-'.trim($number, '-').'.pdf';
    }
}
