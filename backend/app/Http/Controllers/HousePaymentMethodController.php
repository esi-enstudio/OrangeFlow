<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsPaymentPayloads;
use App\Models\House;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;

class HousePaymentMethodController extends Controller
{
    use FormatsPaymentPayloads;

    public function index(): JsonResponse
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        $methods = PaymentMethod::query()
            ->active()
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentMethod $method): array => $this->paymentMethodPayload($method))
            ->values()
            ->all();

        return response()->json([
            'payment_methods' => $methods,
            'payment_config' => [
                'screenshot_required' => (bool) config('billing.payment_screenshot_required', true),
                'screenshot_max_size_kb' => (int) config('billing.payment_proof_max_size_kb', 5120),
                'screenshot_mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
        ]);
    }
}
