<?php

namespace App\Http\Controllers;

use App\Models\PaymentGateway;
use App\Services\GatewayPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GatewayCallbackController extends Controller
{
    public function callback(
        Request $request,
        string $gateway,
        GatewayPaymentService $payments,
    ): RedirectResponse {
        $model = PaymentGateway::query()->where('slug', $gateway)->firstOrFail();
        $url = $payments->callback($model, $request);

        return redirect()->away($url);
    }

    public function webhook(
        Request $request,
        string $gateway,
        GatewayPaymentService $payments,
    ): JsonResponse {
        $model = PaymentGateway::query()->where('slug', $gateway)->firstOrFail();

        return $payments->webhook($model, $request);
    }
}
