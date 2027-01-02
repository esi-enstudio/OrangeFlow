<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Controllers\Concerns\FormatsPlanChangePayloads;
use App\Http\Controllers\Concerns\ResolvesHouseSubscription;
use App\Http\Requests\CancelPlanChangeRequest;
use App\Http\Requests\ConfirmDowngradeRequest;
use App\Http\Requests\ConfirmUpgradeRequest;
use App\Http\Requests\IndexPlanChangeRequest;
use App\Http\Requests\PlanChangePreviewRequest;
use App\Models\House;
use App\Models\SubscriptionPlanChange;
use App\Services\PlanChangeService;
use Illuminate\Http\JsonResponse;

class PlanChangeController extends Controller
{
    use FormatsOrderPayloads, FormatsPlanChangePayloads;
    use ResolvesHouseSubscription;

    public function __construct(private readonly PlanChangeService $planChanges) {}

    public function preview(PlanChangePreviewRequest $request, int $subscription): JsonResponse
    {
        $preview = $this->planChanges->preview(
            $this->findHouseSubscription($subscription),
            (string) $request->validated('plan_id'),
            (string) $request->validated('billing_cycle'),
            $request->validated('coupon_code'),
            $request->user(),
        );

        return response()->json(['plan_change' => $preview]);
    }

    public function confirmUpgrade(ConfirmUpgradeRequest $request, int $subscription): JsonResponse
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
            'plan_change' => $this->planChangePayload($result['change']),
            'order' => $this->orderPayload($result['order']),
            'preview' => $result['preview'],
        ], 201);
    }

    public function confirmDowngrade(ConfirmDowngradeRequest $request, int $subscription): JsonResponse
    {
        $house = tenant();
        $user = $request->user();

        if (! $house instanceof House || $user === null) {
            abort(403);
        }

        $result = $this->planChanges->confirmDowngrade(
            $this->findHouseSubscription($subscription),
            $request->validated(),
            $user,
            $house,
        );

        return response()->json([
            'plan_change' => $this->planChangePayload($result['change']),
            'preview' => $result['preview'],
        ], 201);
    }

    public function cancel(CancelPlanChangeRequest $request, int $planChange): JsonResponse
    {
        $house = tenant();
        $user = $request->user();

        if (! $house instanceof House || $user === null) {
            abort(403);
        }

        $change = $this->planChanges->cancel(
            $this->findHousePlanChange($planChange),
            $user,
            $house,
            $request->validated('reason'),
        );

        return response()->json(['plan_change' => $this->planChangePayload($change)]);
    }

    public function index(IndexPlanChangeRequest $request, int $subscription): JsonResponse
    {
        $subscriptionModel = $this->findHouseSubscription($subscription);
        $this->planChanges->applyScheduledChanges();

        $filters = $request->validated();
        $changes = SubscriptionPlanChange::query()
            ->where('subscription_id', $subscriptionModel->getKey())
            ->with('order')
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'plan_changes' => $changes->getCollection()
                ->map(fn (SubscriptionPlanChange $change): array => $this->planChangePayload($change))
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

    private function findHousePlanChange(int $planChangeId): SubscriptionPlanChange
    {
        return SubscriptionPlanChange::query()
            ->whereKey($planChangeId)
            ->firstOrFail();
    }
}
