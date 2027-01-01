<?php

namespace App\Http\Controllers;

use App\Models\House;
use App\Models\PaymentGateway;
use App\Services\PaymentGatewayManager;
use Illuminate\Http\JsonResponse;

class HousePaymentGatewayController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayManager $manager,
    ) {}

    public function index(): JsonResponse
    {
        $this->activeHouse();

        $gateways = PaymentGateway::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (PaymentGateway $gateway): array {
                $supportsRecurring = false;
                $driverName = null;

                try {
                    $driver = $this->manager->driver($gateway);
                    $supportsRecurring = $driver->supportsRecurring();
                    $driverName = $driver->name();
                } catch (\Throwable) {
                    // Skip details for misconfigured drivers.
                }

                return [
                    'id' => $gateway->getKey(),
                    'name' => $gateway->name,
                    'slug' => $gateway->slug,
                    'driver' => $gateway->driver,
                    'driver_name' => $driverName,
                    'mode' => $gateway->modeEnum()->value,
                    'supports_recurring' => $supportsRecurring,
                ];
            })
            ->filter()
            ->values()
            ->all();

        return response()->json(['payment_gateways' => $gateways]);
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }
}
