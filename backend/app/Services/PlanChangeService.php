<?php

namespace App\Services;

use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PlanChangeException;
use App\Models\House;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanChangeService
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(
        Subscription $subscription,
        string $targetPlanId,
        string $billingCycle,
        ?string $couponCode,
    ): array {
        $status = $subscription->statusEnum();

        if (! in_array($status, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
        ], true)) {
            throw PlanChangeException::invalidSubscriptionStatus($status->value);
        }

        $targetPlan = Plan::query()
            ->purchasable()
            ->whereKey((int) $targetPlanId)
            ->with([
                'prices' => fn ($query) => $query
                    ->where('is_current', true)
                    ->orderBy('id'),
                'features' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('name'),
                'limits' => fn ($query) => $query->orderBy('key'),
            ])
            ->first();

        if ($targetPlan === null) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected plan is not available for purchase.'],
            ]);
        }

        $currentPlan = Plan::query()->withTrashed()->find($subscription->plan_id);

        if ($currentPlan === null) {
            throw PlanChangeException::invalidSubscriptionStatus($status->value);
        }

        if ((int) $targetPlan->getKey() === (int) $subscription->plan_id) {
            throw PlanChangeException::samePlan();
        }

        $direction = (int) $targetPlan->display_order > (int) $currentPlan->display_order
            ? 'upgrade'
            : 'downgrade';

        $checkout = $this->checkout->preview(
            (int) $targetPlan->getKey(),
            $billingCycle,
            $couponCode,
        );

        $oldPlanSnapshot = is_array($subscription->plan_snapshot)
            ? $subscription->plan_snapshot
            : [];
        $oldLimits = $subscription->limits();
        $targetLimits = $targetPlan->limits
            ->mapWithKeys(fn ($limit): array => [$limit->key => $limit->value])
            ->all();

        $warnings = [];
        foreach ($oldLimits as $key => $currentLimit) {
            if (! array_key_exists($key, $targetLimits) || $currentLimit === null) {
                continue;
            }

            $targetLimit = $targetLimits[$key];
            if ($targetLimit !== null && (int) $targetLimit < (int) $currentLimit) {
                $warnings[] = [
                    'key' => $key,
                    'current_limit' => (int) $currentLimit,
                    'target_limit' => (int) $targetLimit,
                    'message' => "The target plan limits {$key} below {$currentLimit}.",
                ];
            }
        }

        $creditAmount = '0.00';
        $chargeAmount = (string) $checkout['total'];

        if ($direction === 'upgrade') {
            $oldPriceSnapshot = is_array($subscription->price_snapshot)
                ? $subscription->price_snapshot
                : [];
            $oldCyclePrice = (string) (
                $oldPriceSnapshot['paid_amount']
                ?? $oldPriceSnapshot['total']
                ?? $oldPlanSnapshot['price']
                ?? '0.00'
            );

            $oldDuration = max(1, (int) $subscription->duration_days);
            $remaining = 0;
            $today = now()->startOfDay();
            $endDate = $subscription->end_date?->copy()->startOfDay();

            if ($endDate !== null && $today->lessThanOrEqualTo($endDate)) {
                $remaining = (int) $today->diffInDays($endDate, false) + 1;
            }

            $remaining = max(0, $remaining);
            $creditRaw = bcdiv(
                bcmul($oldCyclePrice, (string) $remaining, 6),
                (string) $oldDuration,
                6,
            );
            $rounded = bcadd($creditRaw, '0.005', 6);
            $creditAmount = bcdiv($rounded, '1', 2);

            $payableSubtotal = Money::subtract(
                (string) $checkout['subtotal'],
                $creditAmount,
            );
            $afterCredit = Money::subtract(
                $payableSubtotal,
                (string) $checkout['coupon_discount'],
            );
            $chargeAmount = (string) (Money::compare($afterCredit, '0.00') > 0
                ? $afterCredit
                : '0.00');
        }

        $effectiveDate = $direction === 'downgrade'
            ? ($subscription->end_date?->copy()->addDay()->toDateString())
            : now()->startOfDay()->toDateString();

        return [
            'change_type' => $direction,
            'effective_date' => $effectiveDate,
            'credit_amount' => $creditAmount,
            'charge_amount' => $chargeAmount,
            'usage_comparison_available' => false,
            'limit_warnings' => $warnings,
            'target' => [
                'plan' => [
                    'id' => $targetPlan->getKey(),
                    'name' => $targetPlan->name,
                    'slug' => $targetPlan->slug,
                    'description' => $targetPlan->description,
                ],
                'billing_cycle' => $checkout['billing_cycle'],
                'duration_days' => $checkout['duration_days'],
                'plan_price' => $checkout['plan_price'],
                'plan_discount' => $checkout['plan_discount'],
                'subtotal' => $checkout['subtotal'],
                'coupon' => $checkout['coupon'],
                'coupon_discount' => $checkout['coupon_discount'],
                'total_discount' => $checkout['total_discount'],
                'tax_amount' => $checkout['tax_amount'],
                'total' => $checkout['total'],
                'currency' => $checkout['currency'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function confirmUpgrade(
        Subscription $subscription,
        array $input,
        User $actor,
        House $house,
    ): array {
        return DB::transaction(function () use ($subscription, $input, $actor, $house): array {
            $lockedHouse = House::query()->whereKey($house->getKey())->lockForUpdate()->firstOrFail();
            $lockedSubscription = Subscription::query()
                ->whereKey($subscription->getKey())
                ->where('house_id', $lockedHouse->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNoPendingChange($lockedHouse, $lockedSubscription);

            $preview = $this->preview(
                $lockedSubscription,
                (string) $input['plan_id'],
                (string) $input['billing_cycle'],
                $input['coupon_code'] ?? null,
            );

            if ($preview['change_type'] !== 'upgrade') {
                throw PlanChangeException::invalidDirection('downgrade');
            }

            $targetPlan = Plan::query()
                ->purchasable()
                ->whereKey((int) $input['plan_id'])
                ->with([
                    'prices' => fn ($query) => $query->where('is_current', true),
                    'features' => fn ($query) => $query->where('is_active', true),
                    'limits',
                ])
                ->firstOrFail();

            $targetPrice = $targetPlan->prices->first(
                fn (PlanPrice $price): bool => $price->billing_cycle->value === $input['billing_cycle'],
            );

            if ($targetPrice === null) {
                throw ValidationException::withMessages([
                    'billing_cycle' => ['The selected billing cycle is not available for this plan.'],
                ]);
            }

            $change = SubscriptionPlanChange::create([
                'house_id' => $lockedHouse->getKey(),
                'subscription_id' => $lockedSubscription->getKey(),
                'subscription_order_id' => null,
                'payment_id' => null,
                'change_type' => SubscriptionPlanChange::TYPE_UPGRADE,
                'status' => SubscriptionPlanChange::STATUS_PENDING_PAYMENT,
                'old_plan_id' => $lockedSubscription->plan_id,
                'old_plan_snapshot' => $this->subscriptionPlanSnapshot($lockedSubscription),
                'old_price_snapshot' => is_array($lockedSubscription->price_snapshot)
                    ? $lockedSubscription->price_snapshot
                    : [],
                'new_plan_id' => $targetPlan->getKey(),
                'new_plan_snapshot' => $this->planSnapshot($targetPlan),
                'new_price_snapshot' => $this->priceSnapshot($targetPrice, $preview),
                'old_billing_cycle' => $lockedSubscription->billing_cycle,
                'new_billing_cycle' => $input['billing_cycle'],
                'old_duration_days' => $lockedSubscription->duration_days,
                'new_duration_days' => $targetPrice->duration_days,
                'effective_date' => null,
                'credit_amount' => $preview['credit_amount'],
                'charge_amount' => $preview['charge_amount'],
                'currency' => 'BDT',
                'created_by' => $actor->getKey(),
            ]);

            $order = $this->checkout->confirmPlanChange(
                (int) $targetPlan->getKey(),
                (string) $input['billing_cycle'],
                $input['coupon_code'] ?? null,
                $actor,
                $lockedHouse,
                (int) $change->getKey(),
            );

            $change->linkOrder((int) $order->getKey());

            $this->auditLog->record(
                'subscription_plan_change.upgrade_created',
                $change,
                [],
                [
                    'change_type' => 'upgrade',
                    'status' => $change->status,
                    'subscription_id' => $lockedSubscription->getKey(),
                    'subscription_order_id' => $order->getKey(),
                    'old_plan_id' => $lockedSubscription->plan_id,
                    'new_plan_id' => $targetPlan->getKey(),
                    'credit_amount' => $preview['credit_amount'],
                    'charge_amount' => $preview['charge_amount'],
                ],
                $actor,
            );

            return [
                'change' => $change->refresh(),
                'order' => $order,
                'preview' => $preview,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function confirmDowngrade(
        Subscription $subscription,
        array $input,
        User $actor,
        House $house,
    ): SubscriptionPlanChange {
        return DB::transaction(function () use ($subscription, $input, $actor, $house): SubscriptionPlanChange {
            $lockedHouse = House::query()->whereKey($house->getKey())->lockForUpdate()->firstOrFail();
            $lockedSubscription = Subscription::query()
                ->whereKey($subscription->getKey())
                ->where('house_id', $lockedHouse->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNoPendingChange($lockedHouse, $lockedSubscription);

            $preview = $this->preview(
                $lockedSubscription,
                (string) $input['plan_id'],
                (string) $input['billing_cycle'],
                $input['coupon_code'] ?? null,
            );

            if ($preview['change_type'] !== 'downgrade') {
                throw PlanChangeException::invalidDirection('upgrade');
            }

            $targetPlan = Plan::query()
                ->purchasable()
                ->whereKey((int) $input['plan_id'])
                ->with(['prices' => fn ($query) => $query->where('is_current', true), 'features', 'limits'])
                ->firstOrFail();
            $targetPrice = $targetPlan->prices->first(
                fn (PlanPrice $price): bool => $price->billing_cycle->value === $input['billing_cycle'],
            );

            if ($targetPrice === null) {
                throw ValidationException::withMessages([
                    'billing_cycle' => ['The selected billing cycle is not available for this plan.'],
                ]);
            }

            $change = SubscriptionPlanChange::create([
                'house_id' => $lockedHouse->getKey(),
                'subscription_id' => $lockedSubscription->getKey(),
                'subscription_order_id' => null,
                'payment_id' => null,
                'change_type' => SubscriptionPlanChange::TYPE_DOWNGRADE,
                'status' => SubscriptionPlanChange::STATUS_SCHEDULED,
                'old_plan_id' => $lockedSubscription->plan_id,
                'old_plan_snapshot' => $this->subscriptionPlanSnapshot($lockedSubscription),
                'old_price_snapshot' => is_array($lockedSubscription->price_snapshot)
                    ? $lockedSubscription->price_snapshot
                    : [],
                'new_plan_id' => $targetPlan->getKey(),
                'new_plan_snapshot' => $this->planSnapshot($targetPlan),
                'new_price_snapshot' => $this->priceSnapshot($targetPrice, $preview),
                'old_billing_cycle' => $lockedSubscription->billing_cycle,
                'new_billing_cycle' => $input['billing_cycle'],
                'old_duration_days' => $lockedSubscription->duration_days,
                'new_duration_days' => $targetPrice->duration_days,
                'effective_date' => $preview['effective_date'],
                'credit_amount' => '0.00',
                'charge_amount' => '0.00',
                'currency' => 'BDT',
                'created_by' => $actor->getKey(),
            ]);

            $this->auditLog->record(
                'subscription_plan_change.scheduled',
                $change,
                [],
                [
                    'change_type' => 'downgrade',
                    'status' => $change->status,
                    'effective_date' => $change->effective_date?->toDateString(),
                    'old_plan_id' => $lockedSubscription->plan_id,
                    'new_plan_id' => $targetPlan->getKey(),
                ],
                $actor,
            );

            $this->notifications->notifyHouseMembers(
                $lockedHouse,
                'subscription.downgrade.scheduled',
                'Downgrade scheduled',
                "Your downgrade to {$targetPlan->name} is scheduled for {$change->effective_date?->toDateString()}.",
                [
                    'entity_type' => 'plan_change',
                    'entity_id' => $change->getKey(),
                    'change_id' => $change->getKey(),
                    'change_type' => 'downgrade',
                    'effective_date' => $change->effective_date?->toDateString(),
                    'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
                ],
                'subscription.downgrade.scheduled:'.$change->getKey(),
            );

            return $change;
        });
    }

    public function cancel(
        SubscriptionPlanChange $change,
        User $actor,
        House $house,
    ): SubscriptionPlanChange {
        return DB::transaction(function () use ($change, $actor, $house): SubscriptionPlanChange {
            $locked = SubscriptionPlanChange::query()
                ->whereKey($change->getKey())
                ->where('house_id', $house->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== SubscriptionPlanChange::STATUS_SCHEDULED) {
                throw PlanChangeException::notCancellable();
            }

            $locked->markCancelled($actor);

            $this->auditLog->record(
                'subscription_plan_change.cancelled',
                $locked,
                ['status' => SubscriptionPlanChange::STATUS_SCHEDULED],
                [
                    'status' => SubscriptionPlanChange::STATUS_CANCELLED,
                    'cancelled_by' => $actor->getKey(),
                    'cancelled_at' => $locked->cancelled_at?->toIso8601String(),
                ],
                $actor,
            );

            return $locked->refresh();
        });
    }

    public function applyScheduledChanges(?Carbon $effectiveAt = null): int
    {
        $effectiveAt ??= now();
        $applied = 0;

        DB::transaction(function () use ($effectiveAt, &$applied): void {
            $changes = SubscriptionPlanChange::query()
                ->where('change_type', SubscriptionPlanChange::TYPE_DOWNGRADE)
                ->where('status', SubscriptionPlanChange::STATUS_SCHEDULED)
                ->whereDate('effective_date', '<=', $effectiveAt->toDateString())
                ->lockForUpdate()
                ->get();

            foreach ($changes as $change) {
                $subscription = Subscription::query()
                    ->whereKey($change->subscription_id)
                    ->lockForUpdate()
                    ->first();

                if ($subscription === null) {
                    continue;
                }

                $planSnapshot = is_array($change->new_plan_snapshot)
                    ? $change->new_plan_snapshot
                    : [];
                $priceSnapshot = is_array($change->new_price_snapshot)
                    ? $change->new_price_snapshot
                    : [];

                $subscription->applyPlanChange(
                    (int) $change->new_plan_id,
                    (int) ($priceSnapshot['plan_price_id'] ?? $subscription->plan_price_id),
                    (string) $change->new_billing_cycle,
                    (int) $change->new_duration_days,
                    $planSnapshot,
                    $priceSnapshot,
                    $change->effective_date?->toDateString(),
                );

                $change->markApplied();
                $this->auditLog->record(
                    'subscription_plan_change.applied',
                    $change,
                    ['status' => SubscriptionPlanChange::STATUS_SCHEDULED],
                    [
                        'status' => SubscriptionPlanChange::STATUS_APPLIED,
                        'subscription_id' => $subscription->getKey(),
                        'old_plan_id' => $change->old_plan_id,
                        'new_plan_id' => $change->new_plan_id,
                        'effective_date' => $change->effective_date?->toDateString(),
                    ],
                    null,
                );

                $house = House::query()->find($subscription->house_id);
                if ($house !== null) {
                    $this->notifications->notifyHouseMembers(
                        $house,
                        'subscription.downgraded',
                        'Subscription downgraded',
                        'Your subscription plan was downgraded and is effective now.',
                        [
                            'entity_type' => 'plan_change',
                            'entity_id' => $change->getKey(),
                            'change_id' => $change->getKey(),
                            'change_type' => 'downgrade',
                            'effective_date' => $change->effective_date?->toDateString(),
                            'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
                        ],
                        'subscription.downgraded:'.$change->getKey(),
                    );
                }

                $applied++;
            }
        });

        return $applied;
    }

    private function assertNoPendingChange(House $house, Subscription $subscription): void
    {
        $status = $subscription->statusEnum();
        if (! in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            throw PlanChangeException::invalidSubscriptionStatus($status->value);
        }

        $hasPendingOrder = SubscriptionOrder::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('house_id', $house->getKey())
            ->whereIn('status', [
                SubscriptionOrderStatus::PendingPayment->value,
                SubscriptionOrderStatus::PaymentSubmitted->value,
            ])
            ->exists();

        if ($hasPendingOrder) {
            throw PlanChangeException::pendingChangeExists();
        }

        $hasPendingChange = SubscriptionPlanChange::query()
            ->where('subscription_id', $subscription->getKey())
            ->whereIn('status', [
                SubscriptionPlanChange::STATUS_PENDING_PAYMENT,
                SubscriptionPlanChange::STATUS_SCHEDULED,
            ])
            ->exists();

        if ($hasPendingChange) {
            throw PlanChangeException::pendingChangeExists();
        }
    }

    private function subscriptionPlanSnapshot(Subscription $subscription): array
    {
        return is_array($subscription->plan_snapshot) ? $subscription->plan_snapshot : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function planSnapshot(Plan $plan): array
    {
        $limits = $plan->limits
            ->mapWithKeys(fn (PlanLimit $limit): array => [$limit->key => $limit->value])
            ->all();

        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'features' => $plan->features
                ->map(fn ($feature): array => [
                    'id' => $feature->getKey(),
                    'name' => $feature->name,
                    'slug' => $feature->slug,
                ])
                ->values()
                ->all(),
            'limits' => $limits === [] ? (object) [] : $limits,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function priceSnapshot(PlanPrice $price, array $preview): array
    {
        $target = $preview['target'];

        return [
            'plan_price_id' => $price->getKey(),
            'price_version' => $price->version,
            'billing_cycle' => $target['billing_cycle'],
            'plan_price' => $target['plan_price'],
            'plan_discount' => $target['plan_discount'],
            'duration_days' => $target['duration_days'],
            'coupon' => $target['coupon'],
            'subtotal' => $target['subtotal'],
            'coupon_discount' => $target['coupon_discount'],
            'tax_amount' => $target['tax_amount'],
            'total' => $target['total'],
        ];
    }
}
