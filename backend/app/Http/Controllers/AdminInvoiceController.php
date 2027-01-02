<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsInvoicePayloads;
use App\Http\Controllers\Concerns\RendersInvoicePdf;
use App\Http\Requests\IndexInvoiceRequest;
use App\Models\Invoice;
use App\Models\Scopes\HouseScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AdminInvoiceController extends Controller
{
    use FormatsInvoicePayloads, RendersInvoicePdf;

    public function index(IndexInvoiceRequest $request): JsonResponse
    {
        $data = $request->validated();
        $paginator = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json($this->invoiceListPayload($paginator, '/api/admin/invoices'));
    }

    public function show(int $invoice): JsonResponse
    {
        $model = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($invoice)
            ->firstOrFail();

        return response()->json([
            'invoice' => $this->invoicePayload($model, '/api/admin/invoices'),
        ]);
    }

    public function pdf(int $invoice): Response
    {
        $model = Invoice::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($invoice)
            ->firstOrFail();

        return $this->invoicePdfResponse($model);
    }
}
