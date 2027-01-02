<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsInvoicePayloads;
use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Controllers\Concerns\FormatsPaymentPayloads;
use App\Http\Controllers\Concerns\FormatsPlanChangePayloads;
use App\Http\Controllers\Concerns\FormatsRenewalPayloads;
use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionRenewal;
use App\Services\BillingHistoryService;
use Illuminate\Http\JsonResponse;

class BillingHistoryController extends Controller
{
    use FormatsInvoicePayloads, FormatsOrderPayloads, FormatsPaymentPayloads, FormatsPlanChangePayloads, FormatsRenewalPayloads;

    public function __construct(private readonly BillingHistoryService $history) {}

    public function show(): JsonResponse
    {
        $house = tenant();
        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        $history = $this->history->history($house);

        return response()->json([
            'orders' => collect($history['orders'])
                ->map(fn (SubscriptionOrder $order): array => $this->orderPayload($order))
                ->values()
                ->all(),
            'payments' => collect($history['payments'])
                ->map(fn (PaymentSubmission $payment): array => $this->paymentPayload($payment))
                ->values()
                ->all(),
            'invoices' => collect($history['invoices'])
                ->map(fn (Invoice $invoice): array => $this->invoicePayload($invoice))
                ->values()
                ->all(),
            'renewals' => collect($history['renewals'])
                ->map(fn (SubscriptionRenewal $renewal): array => $this->renewalPayload($renewal))
                ->values()
                ->all(),
            'plan_changes' => collect($history['plan_changes'])
                ->map(fn (SubscriptionPlanChange $change): array => $this->planChangePayload($change))
                ->values()
                ->all(),
        ]);
    }
}
