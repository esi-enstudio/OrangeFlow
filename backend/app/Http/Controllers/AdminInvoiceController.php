<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsInvoicePayloads;
use App\Http\Requests\IndexInvoiceRequest;
use App\Models\Invoice;
use App\Models\Scopes\HouseScope;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AdminInvoiceController extends Controller
{
    use FormatsInvoicePayloads;

    public function index(IndexInvoiceRequest $request): JsonResponse
    {
        $data = $request->validated();
        $paginator = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json([
            'invoices' => collect($paginator->items())
                ->map(function (Invoice $invoice): array {
                    $payload = $this->invoicePayload($invoice);
                    $payload['pdf_url'] = "/api/admin/invoices/{$invoice->getKey()}/pdf";

                    return $payload;
                })
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(int $invoice): JsonResponse
    {
        $model = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($invoice)
            ->firstOrFail();
        $payload = $this->invoicePayload($model);
        $payload['pdf_url'] = "/api/admin/invoices/{$model->getKey()}/pdf";

        return response()->json(['invoice' => $payload]);
    }

    public function pdf(int $invoice): Response
    {
        $model = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($invoice)
            ->firstOrFail();

        $pdf = Pdf::loadView('invoices.pdf', ['invoice' => $model])
            ->setPaper('a4', 'portrait');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$model->invoice_number.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
