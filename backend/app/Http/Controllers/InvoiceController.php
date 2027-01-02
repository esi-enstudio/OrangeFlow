<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsInvoicePayloads;
use App\Http\Controllers\Concerns\RendersInvoicePdf;
use App\Http\Controllers\Concerns\ResolvesActiveHouse;
use App\Http\Requests\IndexInvoiceRequest;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class InvoiceController extends Controller
{
    use FormatsInvoicePayloads, RendersInvoicePdf, ResolvesActiveHouse;

    public function index(IndexInvoiceRequest $request): JsonResponse
    {
        $house = $this->activeHouse();
        $data = $request->validated();
        $paginator = Invoice::query()
            ->where('house_id', $house->getKey())
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json($this->invoiceListPayload($paginator));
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

        return $this->invoicePdfResponse($model);
    }
}
