<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;

trait FormatsInvoicePayloads
{
    private function invoicePayload(Invoice $invoice): array
    {
        return [
            'id' => $invoice->getKey(),
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status instanceof InvoiceStatus
                ? $invoice->status->value
                : (string) $invoice->status,
            'status_label' => $invoice->status instanceof InvoiceStatus
                ? $invoice->status->label()
                : 'Issued',
            'house_id' => $invoice->house_id,
            'subscription_id' => $invoice->subscription_id,
            'order_id' => $invoice->subscription_order_id,
            'payment_id' => $invoice->payment_id,
            'plan_id' => $invoice->plan_id,
            'plan_price_id' => $invoice->plan_price_id,
            'currency' => $invoice->currency,
            'subtotal' => (string) $invoice->subtotal,
            'discount' => (string) $invoice->discount,
            'tax' => (string) $invoice->tax,
            'total' => (string) $invoice->total,
            'paid_amount' => (string) $invoice->paid_amount,
            'billing_period_start' => $invoice->billing_period_start?->format('Y-m-d'),
            'billing_period_end' => $invoice->billing_period_end?->format('Y-m-d'),
            'payment_date' => $invoice->payment_date?->format('Y-m-d'),
            'transaction_id' => $invoice->transaction_id,
            'distributor_name' => $invoice->distributor_name,
            'house_snapshot' => $invoice->house_snapshot,
            'plan_snapshot' => $invoice->plan_snapshot,
            'pricing_snapshot' => $invoice->pricing_snapshot,
            'payment_method_snapshot' => $invoice->payment_method_snapshot,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'pdf_url' => "/api/house/invoices/{$invoice->getKey()}/pdf",
        ];
    }
}
