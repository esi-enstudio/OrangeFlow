<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Requests\CheckoutRequest;
use App\Models\House;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    use FormatsOrderPayloads;

    public function preview(CheckoutRequest $request, CheckoutService $checkoutService): JsonResponse
    {
        $this->activeHouse();

        $data = $request->validated();

        return response()->json([
            'checkout' => $checkoutService->preview(
                (int) $data['plan_id'],
                (string) $data['billing_cycle'],
                isset($data['coupon_code']) ? (string) $data['coupon_code'] : null,
            ),
        ]);
    }

    public function confirm(CheckoutRequest $request, CheckoutService $checkoutService): JsonResponse
    {
        $house = $this->activeHouse();
        $data = $request->validated();

        $order = $checkoutService->confirm(
            (int) $data['plan_id'],
            (string) $data['billing_cycle'],
            isset($data['coupon_code']) ? (string) $data['coupon_code'] : null,
            $request->user(),
            $house,
        );

        return response()->json(['order' => $this->orderPayload($order)], 201);
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }
}
