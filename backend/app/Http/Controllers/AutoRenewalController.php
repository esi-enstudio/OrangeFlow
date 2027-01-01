<?php

namespace App\Http\Controllers;

use App\Enums\GatewayCheckoutStatus;
use App\Exceptions\GatewayException;
use App\Http\Requests\GatewayAutoRenewalRequest;
use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\House;
use App\Models\PaymentGateway;
use App\Models\Subscription;
use App\Models\SubscriptionAutoRenewal;
use App\Services\AutoRenewalService;
use App\Services\PaymentGatewayManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AutoRenewalController extends Controller
{
    public function __construct(
        private readonly AutoRenewalService $autoRenewals,
        private readonly PaymentGatewayManager $manager,
    ) {}

    public function show(int $subscription): JsonResponse
    {
        $this->activeHouse();
        $model = $this->findHouseSubscription($subscription);
        $schedule = $this->autoRenewals->findForSubscription($model);

        return response()->json([
            'auto_renewal' => $schedule === null ? null : $this->autoRenewals->payload($schedule),
            'gateways' => $this->gatewayOptions(),
        ]);
    }

    public function update(GatewayAutoRenewalRequest $request, int $subscription): JsonResponse
    {
        $house = $this->activeHouse();
        $model = $this->findHouseSubscription($subscription);
        $gateway = PaymentGateway::query()->findOrFail((int) $request->validated('payment_gateway_id'));

        try {
            $schedule = $this->autoRenewals->enable($model, $gateway, $request->user(), $house);
        } catch (GatewayException $exception) {
            throw $exception;
        }

        return response()->json([
            'auto_renewal' => $this->autoRenewals->payload($schedule),
        ]);
    }

    public function destroy(Request $request, int $subscription): JsonResponse
    {
        $this->activeHouse();
        $model = $this->findHouseSubscription($subscription);
        $schedule = $this->autoRenewals->disable($model, $request->user());

        return response()->json([
            'auto_renewal' => $this->autoRenewals->payload($schedule),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function gatewayOptions(): array
    {
        $scheduleTokenGatewayIds = GatewayPaymentToken::query()
            ->where('is_active', true)
            ->pluck('payment_gateway_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        return PaymentGateway::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (PaymentGateway $gateway) use ($scheduleTokenGatewayIds): ?array {
                try {
                    $driver = $this->manager->driver($gateway);
                } catch (\Throwable) {
                    return null;
                }

                if (! $driver->supportsRecurring()) {
                    return null;
                }

                return [
                    'id' => $gateway->getKey(),
                    'name' => $gateway->name,
                    'slug' => $gateway->slug,
                    'supports_recurring' => true,
                    'has_saved_token' => in_array((int) $gateway->getKey(), $scheduleTokenGatewayIds, true),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }

    private function findHouseSubscription(int $subscriptionId): Subscription
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->firstOrFail();
    }
}
