<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

trait RendersInvoicePdf
{
    protected function invoicePdfResponse(Invoice $invoice): Response
    {
        $pdf = Pdf::loadView('invoices.pdf', ['invoice' => $invoice])
            ->setPaper('a4', 'portrait');

        $filename = preg_replace('/[^A-Za-z0-9._-]/', '', (string) $invoice->invoice_number) ?: 'invoice';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
