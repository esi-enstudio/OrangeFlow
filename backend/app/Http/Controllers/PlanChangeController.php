<?php

namespace App\Http\Controllers;

use App\Http\Requests\CancelPlanChangeRequest;
use App\Http\Requests\PlanChangePreviewRequest;
use App\Models\House;
use App\Models\Subscription;
use App\Models\SubscriptionPlanChange;
use App\Services\PlanChangeService;
use Illuminate\Http\JsonResponse;

class PlanChangeController extends Controller
{
    public function __construct(private readonly PlanChangeService $planChanges) {}

    public function preview(PlanChangePreviewRequest $request, int $subscription): JsonResponse
    {
        $preview = $this->planChanges->preview(
            $this->findHouseSubscription($subscription),
            (string) $request->validated('plan_id'),
            (string) $request->validated('billing_cycle'),
            $request->validated('coupon_code'),
        );

        return response()->json(['plan_change' => $preview]);
    }

    public function confirmUpgrade(PlanChangePreviewRequest $request, int $subscription): JsonResponse
    {
        $house = tenant();
        $user = $request->user();

        if (! $house instanceof House || $user === null) {
            abort(403);
        }

        $result = $this->planChanges->confirmUpgrade(
            $this->findHouseSubscription($subscription),
            $request->validated(),
            $user,
            $house,
        );

        return response()->json([
            'plan_change' => $this->payload($result['change']),
            'order' => $this->formatOrder($result['order']),
            'preview' => $result['preview'],
        ], 201);
    }

    public function confirmDowngrade(PlanChangePreviewRequest $request, int $subscription): JsonResponse
    {
        $house = tenant();
        $user = $request->user();

        if (! $house instanceof House || $user === null) {
            abort(403);
        }

        $change = $this->planChanges->confirmDowngrade(
            $this->findHouseSubscription($subscription),
            $request->validated(),
            $user,
            $house,
        );

        return response()->json(['plan_change' => $this->payload($change)], 201);
    }

    public function cancel(CancelPlanChangeRequest $request, int $planChange): JsonResponse
    {
        $house = tenant();
        $user = $request->user();

        if (! $house instanceof House || $user === null) {
            abort(403);
        }

        $change = $this->planChanges->cancel($this->findHousePlanChange($planChange), $user, $house);

        return response()->json(['plan_change' => $this->payload($change)]);
    }

    public function index(int $subscription): JsonResponse
    {
        $subscriptionModel = $this->findHouseSubscription($subscription);
        $this->planChanges->applyScheduledChanges();

        $changes = SubscriptionPlanChange::query()
            ->where('subscription_id', $subscriptionModel->getKey())
            ->latest('created_at')
            ->paginate(request()->integer('per_page', 20));

        return response()->json([
            'plan_changes' => $changes->getCollection()
                ->map(fn (SubscriptionPlanChange $change): array => $this->payload($change))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $changes->currentPage(),
                'last_page' => $changes->lastPage(),
                'per_page' => $changes->perPage(),
                'total' => $changes->total(),
            ],
        ]);
    }

    private function findHouseSubscription(int $subscriptionId): Subscription
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->firstOrFail();
    }

    private function findHousePlanChange(int $planChangeId): SubscriptionPlanChange
    {
        return SubscriptionPlanChange::query()
            ->whereKey($planChangeId)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(SubscriptionPlanChange $change): array
    {
        return [
            'id' => $change->getKey(),
            'subscription_id' => $change->subscription_id,
            'order_id' => $change->subscription_order_id,
            'payment_id' => $change->payment_id,
            'change_type' => $change->change_type,
            'status' => $change->status,
            'old_plan_id' => $change->old_plan_id,
            'new_plan_id' => $change->new_plan_id,
            'old_billing_cycle' => $change->old_billing_cycle,
            'new_billing_cycle' => $change->new_billing_cycle,
            'old_duration_days' => $change->old_duration_days,
            'new_duration_days' => $change->new_duration_days,
            'effective_date' => $change->effective_date?->toDateString(),
            'credit_amount' => (string) $change->credit_amount,
            'charge_amount' => (string) $change->charge_amount,
            'currency' => $change->currency,
            'reason' => $change->reason,
            'created_at' => $change->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrder($order): array
    {
        return [
            'id' => $order->getKey(),
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'order_type' => $order->order_type,
            'plan_change_id' => $order->plan_change_id,
            'total' => (string) $order->total_amount,
            'currency' => $order->currency,
        ];
    }
}
