<?php

namespace App\Services;

use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PlanChangeException;
use App\Models\House;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use App\Support\Money;
use App\Support\PlanLimitWarnings;
use App\Support\PlanSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanChangeService
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly SubscriptionOrderService $orders,
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
        private readonly HouseContextRunner $context,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(
        Subscription $subscription,
        string $targetPlanId,
        string $billingCycle,
        ?string $couponCode,
        ?User $actor = null,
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
            ->with(Plan::detailRelations(true))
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
        $targetLimits = $targetPlan->limits
            ->mapWithKeys(fn ($limit): array => [$limit->key => $limit->value])
            ->all();
        $warnings = PlanLimitWarnings::compare($subscription->limits(), $targetLimits);

        $creditAmount = '0.00';
        $chargeAmount = '0.00';

        if ($direction === 'upgrade') {
            $oldCyclePrice = $this->oldCyclePrice($subscription, $oldPlanSnapshot);
            $oldDuration = max(1, (int) $subscription->duration_days);
            $today = now()->startOfDay();
            $endDate = $subscription->end_date?->copy()->startOfDay();
            $remaining = $endDate === null
                ? 1
                : max(1, (int) $today->diffInDays($endDate, false) + 1);

            $creditAmount = Money::proportionOf(
                $oldCyclePrice,
                (string) $remaining,
                (string) $oldDuration,
            );

            $afterCredit = Money::subtract(
                Money::subtract((string) $checkout['subtotal'], $creditAmount),
                (string) $checkout['coupon_discount'],
            );
            $chargeAmount = Money::compare($afterCredit, '0.00') > 0
                ? $afterCredit
                : '0.00';
        }

        $effectiveDate = $direction === 'downgrade'
            ? ($subscription->end_date?->copy()->addDay()->toDateString())
            : now()->startOfDay()->toDateString();

        $preview = [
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

        if ($direction === 'upgrade' && $actor !== null) {
            $this->auditLog->record(
                'subscription_plan_change.upgrade_previewed',
                $subscription,
                [],
                [
                    'subscription_id' => $subscription->getKey(),
                    'old_plan_id' => $subscription->plan_id,
                    'new_plan_id' => $targetPlan->getKey(),
                    'billing_cycle' => $checkout['billing_cycle'],
                    'credit_amount' => $creditAmount,
                    'charge_amount' => $chargeAmount,
                    'effective_date' => $effectiveDate,
                    'limit_warning_count' => count($warnings),
                ],
                $actor,
            );
        }

        return $preview;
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

            $this->orders->expireOverdueOrders($lockedHouse);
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

            [$targetPlan, $targetPrice] = $this->resolveTarget(
                (int) $input['plan_id'],
                (string) $input['billing_cycle'],
            );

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
                'new_plan_snapshot' => PlanSnapshot::fromPlan($targetPlan),
                'new_price_snapshot' => $this->priceSnapshot($targetPrice, $preview),
                'old_billing_cycle' => $lockedSubscription->billing_cycle,
                'new_billing_cycle' => $input['billing_cycle'],
                'old_duration_days' => $lockedSubscription->duration_days,
                'new_duration_days' => $targetPrice->duration_days,
                'effective_date' => null,
                'credit_amount' => $preview['credit_amount'],
                'charge_amount' => $preview['charge_amount'],
                'currency' => 'BDT',
                'reason' => $this->normalizeReason($input['reason'] ?? null),
                'created_by' => $actor->getKey(),
            ]);

            $order = $this->checkout->confirmPlanChange(
                (int) $targetPlan->getKey(),
                (string) $input['billing_cycle'],
                $input['coupon_code'] ?? null,
                $actor,
                $lockedHouse,
                (int) $change->getKey(),
                (string) $preview['credit_amount'],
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
     * @return array{change: SubscriptionPlanChange, preview: array<string, mixed>}
     */
    public function confirmDowngrade(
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

            $this->orders->expireOverdueOrders($lockedHouse);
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

            [$targetPlan, $targetPrice] = $this->resolveTarget(
                (int) $input['plan_id'],
                (string) $input['billing_cycle'],
            );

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
                'new_plan_snapshot' => PlanSnapshot::fromPlan($targetPlan),
                'new_price_snapshot' => $this->priceSnapshot($targetPrice, $preview),
                'old_billing_cycle' => $lockedSubscription->billing_cycle,
                'new_billing_cycle' => $input['billing_cycle'],
                'old_duration_days' => $lockedSubscription->duration_days,
                'new_duration_days' => $targetPrice->duration_days,
                'effective_date' => $preview['effective_date'],
                'credit_amount' => '0.00',
                'charge_amount' => '0.00',
                'currency' => 'BDT',
                'reason' => $this->normalizeReason($input['reason'] ?? null),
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

            return [
                'change' => $change,
                'preview' => $preview,
            ];
        });
    }

    public function cancel(
        SubscriptionPlanChange $change,
        User $actor,
        House $house,
        ?string $reason = null,
    ): SubscriptionPlanChange {
        return DB::transaction(function () use ($change, $actor, $house, $reason): SubscriptionPlanChange {
            $locked = SubscriptionPlanChange::query()
                ->whereKey($change->getKey())
                ->where('house_id', $house->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== SubscriptionPlanChange::STATUS_SCHEDULED) {
                throw PlanChangeException::notCancellable();
            }

            $effectiveDate = $locked->effective_date?->copy()->startOfDay();

            if ($effectiveDate !== null && now()->startOfDay()->greaterThanOrEqualTo($effectiveDate)) {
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
                    'cancellation_reason' => $this->normalizeReason($reason),
                ],
                $actor,
            );

            return $locked->refresh();
        });
    }

    public function applyScheduledChanges(?Carbon $effectiveAt = null): int
    {
        $effectiveAt ??= now();

        $houseIds = SubscriptionPlanChange::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('change_type', SubscriptionPlanChange::TYPE_DOWNGRADE)
            ->where('status', SubscriptionPlanChange::STATUS_SCHEDULED)
            ->whereDate('effective_date', '<=', $effectiveAt->toDateString())
            ->distinct()
            ->pluck('house_id');

        $applied = 0;

        foreach ($houseIds as $houseId) {
            $house = House::query()->find($houseId);

            if ($house === null || ! $house->isActive()) {
                continue;
            }

            $applied += (int) $this->context->run(
                $house,
                fn (): int => $this->applyScheduledForHouse($house, $effectiveAt),
            );
        }

        return $applied;
    }

    private function applyScheduledForHouse(House $house, Carbon $effectiveAt): int
    {
        return DB::transaction(function () use ($house, $effectiveAt): int {
            $lockedHouse = House::query()
                ->whereKey($house->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedHouse->isActive()) {
                return 0;
            }

            $changes = SubscriptionPlanChange::query()
                ->where('house_id', $lockedHouse->getKey())
                ->where('change_type', SubscriptionPlanChange::TYPE_DOWNGRADE)
                ->where('status', SubscriptionPlanChange::STATUS_SCHEDULED)
                ->whereDate('effective_date', '<=', $effectiveAt->toDateString())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $applied = 0;

            foreach ($changes as $change) {
                $subscription = Subscription::query()
                    ->whereKey($change->subscription_id)
                    ->where('house_id', $lockedHouse->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($subscription === null) {
                    continue;
                }

                if (! in_array($subscription->statusEnum(), [
                    SubscriptionStatus::Active,
                    SubscriptionStatus::Trialing,
                    SubscriptionStatus::Expired,
                ], true)) {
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
                    true,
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

                $this->notifications->notifyHouseMembers(
                    $lockedHouse,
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

                $applied++;
            }

            return $applied;
        });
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
            ->withoutGlobalScope(HouseScope::class)
            ->where('house_id', $house->getKey())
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
     * @param  array<string, mixed>  $oldPlanSnapshot
     */
    private function oldCyclePrice(Subscription $subscription, array $oldPlanSnapshot): string
    {
        $priceSnapshot = is_array($subscription->price_snapshot)
            ? $subscription->price_snapshot
            : [];

        foreach (['final_price', 'total', 'paid_amount', 'subtotal'] as $key) {
            if (isset($priceSnapshot[$key]) && is_scalar($priceSnapshot[$key])) {
                return Money::normalize((string) $priceSnapshot[$key]);
            }
        }

        $planPrice = $priceSnapshot['plan_price'] ?? null;
        if (is_scalar($planPrice)) {
            $planDiscount = $priceSnapshot['plan_discount'] ?? '0.00';

            return Money::subtract(
                (string) $planPrice,
                is_scalar($planDiscount) ? (string) $planDiscount : '0.00',
            );
        }

        $fallback = $oldPlanSnapshot['price'] ?? '0.00';

        return Money::normalize(is_scalar($fallback) ? (string) $fallback : '0.00');
    }

    private function normalizeReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $normalized = trim($reason);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @return array{0: Plan, 1: PlanPrice}
     */
    private function resolveTarget(int $planId, string $billingCycle): array
    {
        $targetPlan = Plan::query()
            ->purchasable()
            ->whereKey($planId)
            ->with(Plan::detailRelations(true))
            ->firstOrFail();

        $targetPrice = $targetPlan->prices->first(
            fn (PlanPrice $price): bool => $price->billing_cycle->value === $billingCycle,
        );

        if ($targetPrice === null) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['The selected billing cycle is not available for this plan.'],
            ]);
        }

        return [$targetPlan, $targetPrice];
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
            'final_price' => $target['total'],
            'total' => $target['total'],
        ];
    }
}
