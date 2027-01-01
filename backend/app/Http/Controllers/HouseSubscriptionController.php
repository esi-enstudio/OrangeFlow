<?php

namespace App\Http\Controllers;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Concerns\FormatsSubscriptionPayloads;
use App\Models\House;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HouseSubscriptionController extends Controller
{
    use FormatsSubscriptionPayloads;

    public function show(SubscriptionService $subscriptions): JsonResponse
    {
        $house = $this->activeHouse();
        $subscription = $subscriptions->currentForHouse($house);

        return response()->json([
            'subscription' => $subscription === null
                ? null
                : $this->subscriptionPayload($subscription),
        ]);
    }

    public function features(Request $request): JsonResponse
    {
        $subscription = $this->requestSubscription($request);

        return response()->json([
            'features' => $this->normalizedSubscriptionFeatures($subscription),
        ]);
    }

    public function feature(Request $request, string $feature): JsonResponse
    {
        $subscription = $this->requestSubscription($request);
        $status = $subscription->status instanceof SubscriptionStatus
            ? $subscription->status
            : SubscriptionStatus::from((string) $subscription->status);

        return response()->json([
            'feature' => [
                'slug' => strtolower($feature),
                'allowed' => true,
            ],
            'subscription' => [
                'id' => $subscription->getKey(),
                'plan' => [
                    'id' => $subscription->plan_snapshot['id'] ?? $subscription->plan_id,
                    'name' => $subscription->plan_snapshot['name'] ?? null,
                    'slug' => $subscription->plan_snapshot['slug'] ?? null,
                ],
                'status' => $status->value,
                'status_label' => $status->label(),
                'end_date' => $this->dateString($subscription->end_date),
                'remaining_days' => $subscription->remainingDays(),
            ],
        ]);
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }

    private function requestSubscription(Request $request): Subscription
    {
        $subscription = $request->attributes->get('current_subscription');

        abort_unless(
            $subscription instanceof Subscription,
            403,
            'Your subscription is not active. Please renew your plan.',
        );

        return $subscription;
    }
}
