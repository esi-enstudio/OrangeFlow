<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Controllers\Concerns\FormatsRenewalPayloads;
use App\Http\Requests\IndexRenewalRequest;
use App\Http\Requests\RenewalCheckoutRequest;
use App\Models\House;
use App\Models\Subscription;
use App\Models\SubscriptionRenewal;
use App\Services\RenewalService;
use Illuminate\Http\JsonResponse;

class RenewalController extends Controller
{
    use FormatsOrderPayloads, FormatsRenewalPayloads;

    public function index(IndexRenewalRequest $request, RenewalService $renewals): JsonResponse
    {
        $house = $this->activeHouse();
        $filters = $request->validated();
        $paginator = $renewals->paginate($house, (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'renewals' => collect($paginator->items())
                ->map(fn (SubscriptionRenewal $renewal): array => $this->renewalPayload($renewal))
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

    public function preview(
        RenewalCheckoutRequest $request,
        int $subscription,
        RenewalService $renewals,
    ): JsonResponse {
        $house = $this->activeHouse();
        $subscriptionModel = $this->findHouseSubscription($subscription);
        $data = $request->validated();

        return response()->json($renewals->preview(
            $subscriptionModel,
            (string) $data['billing_cycle'],
            isset($data['coupon_code']) ? (string) $data['coupon_code'] : null,
            $house,
        ));
    }

    public function confirm(
        RenewalCheckoutRequest $request,
        int $subscription,
        RenewalService $renewals,
    ): JsonResponse {
        $house = $this->activeHouse();
        $subscriptionModel = $this->findHouseSubscription($subscription);
        $data = $request->validated();

        $order = $renewals->confirm(
            $subscriptionModel,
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

    private function findHouseSubscription(int $subscriptionId): Subscription
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->firstOrFail();
    }
}
