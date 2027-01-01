<?php

namespace App\Http\Controllers;

use App\Http\Requests\InitiateGatewayCheckoutRequest;
use App\Models\GatewayCheckout;
use App\Models\House;
use App\Models\PaymentGateway;
use App\Models\SubscriptionOrder;
use App\Services\GatewayCheckoutService;
use Illuminate\Http\JsonResponse;

class GatewayCheckoutController extends Controller
{
    public function store(
        InitiateGatewayCheckoutRequest $request,
        int $order,
        GatewayCheckoutService $checkouts,
    ): JsonResponse {
        $house = $this->activeHouse();
        $subscriptionOrder = SubscriptionOrder::query()
            ->whereKey($order)
            ->firstOrFail();
        $gateway = PaymentGateway::query()->findOrFail((int) $request->validated('payment_gateway_id'));

        $result = $checkouts->initiate($subscriptionOrder, $gateway, $request->user(), $house);

        return response()->json([
            'checkout' => $this->checkoutPayload($result['checkout'], $gateway),
            'redirect_url' => $result['redirect_url'],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(GatewayCheckout $checkout, PaymentGateway $gateway): array
    {
        return [
            'id' => $checkout->getKey(),
            'reference' => $checkout->reference,
            'order_id' => $checkout->subscription_order_id,
            'amount' => $checkout->amount,
            'currency' => $checkout->currency,
            'status' => $checkout->statusEnum()->value,
            'status_label' => $checkout->statusEnum()->label(),
            'attempt_number' => (int) $checkout->attempt_number,
            'gateway' => [
                'id' => $gateway->getKey(),
                'name' => $gateway->name,
                'slug' => $gateway->slug,
            ],
            'initiated_at' => $checkout->initiated_at?->toIso8601String(),
        ];
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }
}
