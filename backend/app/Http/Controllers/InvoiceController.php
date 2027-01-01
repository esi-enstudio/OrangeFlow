<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsInvoicePayloads;
use App\Http\Requests\IndexInvoiceRequest;
use App\Models\House;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class InvoiceController extends Controller
{
    use FormatsInvoicePayloads;

    public function index(IndexInvoiceRequest $request): JsonResponse
    {
        $house = $this->activeHouse();
        $data = $request->validated();
        $paginator = Invoice::query()
            ->where('house_id', $house->getKey())
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json([
            'invoices' => collect($paginator->items())
                ->map(fn (Invoice $invoice): array => $this->invoicePayload($invoice))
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
        $house = $this->activeHouse();
        $model = Invoice::query()
            ->whereKey($invoice)
            ->where('house_id', $house->getKey())
            ->firstOrFail();

        return response()->json(['invoice' => $this->invoicePayload($model)]);
    }

    public function pdf(int $invoice): Response
    {
        $house = $this->activeHouse();
        $model = Invoice::query()
            ->whereKey($invoice)
            ->where('house_id', $house->getKey())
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

    private function activeHouse(): House
    {
        $house = tenant();
        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }
}
