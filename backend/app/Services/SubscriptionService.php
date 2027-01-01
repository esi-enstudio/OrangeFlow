<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PlanChangeException;
use App\Exceptions\SubscriptionException;
use App\Models\House;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionAutoRenewal;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Create the active subscription for a paid order.
     *
     * Runs inside the caller's approval transaction when invoked by the payment
     * verification service. Replaces any existing active/trialing subscription
     * for the House so only one primary active subscription exists.
     */
    public function activateFromPaidOrder(
        SubscriptionOrder $order,
        ?PaymentSubmission $payment = null,
        ?User $actor = null,
    ): Subscription {
        $house = House::query()->findOrFail($order->house_id);

        if (! $house->isActive()) {
            throw SubscriptionException::houseInactive();
        }

        /** @var Subscription $subscription */
        $subscription = $this->inHouseContext($house, function () use ($house, $order, $payment, $actor): Subscription {
            return DB::transaction(function () use ($house, $order, $payment, $actor): Subscription {
                $lockedHouse = House::query()
                    ->whereKey($house->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedOrder = SubscriptionOrder::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $orderStatus = $lockedOrder->status instanceof SubscriptionOrderStatus
                    ? $lockedOrder->status
                    : SubscriptionOrderStatus::from((string) $lockedOrder->status);

                if ($orderStatus !== SubscriptionOrderStatus::Paid) {
                    throw SubscriptionException::orderNotPaid($orderStatus);
                }

                $existing = Subscription::query()
                    ->where('subscription_order_id', $lockedOrder->getKey())
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                if ($lockedOrder->isRenewal()) {
                    return $this->applyRenewalFromPaidOrder($lockedHouse, $lockedOrder, $payment, $actor);
                }

                if ($lockedOrder->isPlanChange()) {
                    return $this->applyApprovedPlanChangeLocked(
                        $lockedHouse,
                        $lockedOrder,
                        $payment,
                        $actor,
                    );
                }

                $this->expireForHouse($lockedHouse);

                $activeSubscriptions = Subscription::query()
                    ->where('house_id', $lockedHouse->getKey())
                    ->whereIn('status', [
                        SubscriptionStatus::Active->value,
                        SubscriptionStatus::Trialing->value,
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($activeSubscriptions as $activeSubscription) {
                    $this->applyTransition(
                        $activeSubscription,
                        SubscriptionStatus::Cancelled,
                        $actor,
                        'subscription.cancelled',
                        [
                            'reason' => 'Superseded by a new subscription',
                            'superseded_by_order_id' => $lockedOrder->getKey(),
                        ],
                    );
                }

                $startDate = now()->startOfDay();
                $durationDays = max(1, (int) $lockedOrder->duration_days);
                $endDate = $startDate->copy()->addDays($durationDays - 1);
                $billingCycle = $lockedOrder->billing_cycle instanceof BillingCycle
                    ? $lockedOrder->billing_cycle->value
                    : (string) $lockedOrder->billing_cycle;
                $planSnapshot = is_array($lockedOrder->plan_snapshot)
                    ? $lockedOrder->plan_snapshot
                    : [];
                $priceSnapshot = is_array($lockedOrder->pricing_snapshot)
                    ? $lockedOrder->pricing_snapshot
                    : [];

                $priceSnapshot = array_merge($priceSnapshot, [
                    'order_id' => $lockedOrder->getKey(),
                    'order_number' => $lockedOrder->order_number,
                    'currency' => $lockedOrder->currency,
                    'paid_amount' => $lockedOrder->total_amount,
                    'payment_id' => $payment?->getKey(),
                    'transaction_id' => $payment?->transaction_id,
                ]);

                $subscription = Subscription::create([
                    'house_id' => (string) $lockedHouse->getKey(),
                    'subscription_order_id' => $lockedOrder->getKey(),
                    'plan_id' => $lockedOrder->plan_id,
                    'plan_price_id' => $lockedOrder->plan_price_id,
                    'status' => SubscriptionStatus::Active,
                    'billing_cycle' => $billingCycle,
                    'duration_days' => $durationDays,
                    'currency' => $lockedOrder->currency,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'activated_at' => now(),
                    'plan_snapshot' => $planSnapshot,
                    'price_snapshot' => $priceSnapshot,
                ]);

                $this->auditLog->record(
                    'subscription.activated',
                    $subscription,
                    [],
                    [
                        'status' => SubscriptionStatus::Active->value,
                        'house_id' => (string) $subscription->house_id,
                        'subscription_order_id' => $subscription->subscription_order_id,
                        'order_number' => $lockedOrder->order_number,
                        'plan_id' => $subscription->plan_id,
                        'plan_name' => $planSnapshot['name'] ?? null,
                        'billing_cycle' => $subscription->billing_cycle,
                        'duration_days' => $subscription->duration_days,
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString(),
                        'activated_at' => $subscription->activated_at?->toIso8601String(),
                        'currency' => $subscription->currency,
                        'payment_id' => $payment?->getKey(),
                    ],
                    $actor,
                );

                $activatedPlanName = is_array($subscription->plan_snapshot)
                    ? ($subscription->plan_snapshot['name'] ?? 'plan')
                    : 'plan';
                $this->notifications->notifyHouseMembers(
                    $lockedHouse,
                    'subscription.activated',
                    'Subscription activated',
                    "Your {$activatedPlanName} subscription is now active.",
                    [
                        'entity_type' => 'subscription',
                        'entity_id' => $subscription->getKey(),
                        'subscription_id' => $subscription->getKey(),
                        'end_date' => $endDate->toDateString(),
                        'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
                    ],
                    'subscription.activated:'.$subscription->getKey(),
                );

                return $subscription->refresh();
            });
        });

        return $subscription;
    }

    public function applyApprovedPlanChange(
        SubscriptionOrder $order,
        ?PaymentSubmission $payment,
        ?User $actor,
    ): Subscription {
        $house = House::query()->findOrFail($order->house_id);

        if (! $house->isActive()) {
            throw PlanChangeException::invalidSubscriptionStatus('house_inactive');
        }

        return $this->inHouseContext($house, function () use ($house, $order, $payment, $actor): Subscription {
            return DB::transaction(function () use ($house, $order, $payment, $actor): Subscription {
                $lockedHouse = House::query()
                    ->whereKey($house->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedOrder = SubscriptionOrder::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $orderStatus = $lockedOrder->status instanceof SubscriptionOrderStatus
                    ? $lockedOrder->status
                    : SubscriptionOrderStatus::from((string) $lockedOrder->status);

                if ($orderStatus !== SubscriptionOrderStatus::Paid) {
                    throw PlanChangeException::upgradeNotPaid();
                }

                return $this->applyApprovedPlanChangeLocked(
                    $lockedHouse,
                    $lockedOrder,
                    $payment,
                    $actor,
                );
            });
        });
    }

    private function applyApprovedPlanChangeLocked(
        House $lockedHouse,
        SubscriptionOrder $lockedOrder,
        ?PaymentSubmission $payment,
        ?User $actor,
    ): Subscription {
        if ($lockedOrder->plan_change_id === null) {
            throw PlanChangeException::invalidSubscriptionStatus('missing_plan_change');
        }

        $change = SubscriptionPlanChange::query()
            ->whereKey($lockedOrder->plan_change_id)
            ->lockForUpdate()
            ->first();

        if ($change === null) {
            throw PlanChangeException::invalidSubscriptionStatus('missing_plan_change');
        }

        if ($change->status === SubscriptionPlanChange::STATUS_APPLIED) {
            return Subscription::query()
                ->whereKey($change->subscription_id)
                ->where('house_id', $lockedHouse->getKey())
                ->firstOrFail();
        }

        if ($change->status !== SubscriptionPlanChange::STATUS_PENDING_PAYMENT) {
            throw PlanChangeException::invalidSubscriptionStatus((string) $change->status);
        }

        $subscription = Subscription::query()
            ->whereKey($change->subscription_id)
            ->where('house_id', $lockedHouse->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $planSnapshot = is_array($change->new_plan_snapshot)
            ? $change->new_plan_snapshot
            : [];
        $priceSnapshot = is_array($change->new_price_snapshot)
            ? $change->new_price_snapshot
            : [];
        $priceSnapshot = array_merge($priceSnapshot, [
            'order_id' => $lockedOrder->getKey(),
            'order_number' => $lockedOrder->order_number,
            'currency' => $lockedOrder->currency,
            'paid_amount' => $lockedOrder->total_amount,
            'payment_id' => $payment?->getKey(),
            'transaction_id' => $payment?->transaction_id,
        ]);

        $subscription->applyPlanChange(
            (int) $change->new_plan_id,
            (int) ($priceSnapshot['plan_price_id'] ?? $subscription->plan_price_id),
            (string) $change->new_billing_cycle,
            (int) $change->new_duration_days,
            $planSnapshot,
            $priceSnapshot,
        );

        $change->markApplied($actor, $payment);

        $this->auditLog->record(
            'subscription_plan_change.applied',
            $change,
            [
                'status' => SubscriptionPlanChange::STATUS_PENDING_PAYMENT,
                'subscription_status' => SubscriptionStatus::Active->value,
            ],
            [
                'status' => SubscriptionPlanChange::STATUS_APPLIED,
                'subscription_status' => SubscriptionStatus::Active->value,
                'subscription_id' => $subscription->getKey(),
                'old_plan_id' => $change->old_plan_id,
                'new_plan_id' => $change->new_plan_id,
                'start_date' => $subscription->start_date?->toDateString(),
                'end_date' => $subscription->end_date?->toDateString(),
                'approved_by' => $actor?->getKey(),
                'approved_at' => now()->toIso8601String(),
            ],
            $actor,
        );

        $changeType = (string) $change->change_type === 'downgrade'
            ? 'downgrade'
            : 'upgrade';
        $newPlanName = is_array($change->new_plan_snapshot)
            ? ($change->new_plan_snapshot['name'] ?? 'plan')
            : 'plan';
        $this->notifications->notifyHouseMembers(
            $lockedHouse,
            'subscription.'.$changeType,
            'Subscription '.($changeType === 'upgrade' ? 'upgraded' : 'downgraded'),
            "Your subscription was {$changeType}d to {$newPlanName}.",
            [
                'entity_type' => 'plan_change',
                'entity_id' => $change->getKey(),
                'subscription_id' => $subscription->getKey(),
                'change_id' => $change->getKey(),
                'change_type' => $changeType,
                'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
            ],
            'subscription.'.$changeType.':'.$change->getKey(),
        );

        return $subscription->refresh();
    }

    /**
     * Extend/restart the renewal target subscription from a paid renewal order.
     *
     * Active/trialing subscriptions extend from the day after their current
     * inclusive end_date; expired subscriptions restart from the approval date.
     */
    private function applyRenewalFromPaidOrder(
        House $lockedHouse,
        SubscriptionOrder $lockedOrder,
        ?PaymentSubmission $payment,
        ?User $actor,
    ): Subscription {
        $existingRenewal = SubscriptionRenewal::query()
            ->where('subscription_order_id', $lockedOrder->getKey())
            ->first();

        if ($existingRenewal !== null) {
            return Subscription::query()
                ->findOrFail($existingRenewal->subscription_id)
                ->refresh();
        }

        if ($lockedOrder->renewal_subscription_id === null) {
            throw SubscriptionException::renewalMissingSubscription();
        }

        $this->expireForHouse($lockedHouse);

        $subscription = Subscription::query()
            ->whereKey($lockedOrder->renewal_subscription_id)
            ->where('house_id', $lockedHouse->getKey())
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            throw SubscriptionException::renewalMissingSubscription();
        }

        $previousStatus = $subscription->statusEnum();

        if (! in_array($previousStatus, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
            SubscriptionStatus::Expired,
        ], true)) {
            throw SubscriptionException::notRenewable($previousStatus);
        }

        $today = now()->startOfDay();
        $durationDays = max(1, (int) $lockedOrder->duration_days);
        $previousStart = $subscription->start_date?->format('Y-m-d');
        $previousEnd = $subscription->end_date?->format('Y-m-d');
        $currentEnd = $subscription->end_date?->copy()->startOfDay();
        $isActiveWindow = $previousStatus->grantsAccess()
            && $currentEnd !== null
            && $today->lessThanOrEqualTo($currentEnd);

        if ($isActiveWindow) {
            $renewalType = 'extension';
            $newStart = $currentEnd->copy()->addDay()->startOfDay();
            $newEnd = $newStart->copy()->addDays($durationDays - 1);
            $activatedAt = null;
        } else {
            $renewalType = 'restart';
            $newStart = $today->copy();
            $newEnd = $newStart->copy()->addDays($durationDays - 1);
            $activatedAt = now();
        }

        $planSnapshot = is_array($lockedOrder->plan_snapshot)
            ? $lockedOrder->plan_snapshot
            : [];
        $priceSnapshot = is_array($lockedOrder->pricing_snapshot)
            ? $lockedOrder->pricing_snapshot
            : [];
        $priceSnapshot = array_merge($priceSnapshot, [
            'order_id' => $lockedOrder->getKey(),
            'order_number' => $lockedOrder->order_number,
            'currency' => $lockedOrder->currency,
            'paid_amount' => $lockedOrder->total_amount,
            'payment_id' => $payment?->getKey(),
            'transaction_id' => $payment?->transaction_id,
        ]);

        $renewal = SubscriptionRenewal::create([
            'house_id' => (string) $lockedHouse->getKey(),
            'subscription_id' => $subscription->getKey(),
            'subscription_order_id' => $lockedOrder->getKey(),
            'payment_id' => $payment?->getKey(),
            'renewal_type' => $renewalType,
            'previous_status' => $previousStatus->value,
            'previous_start_date' => $previousStart,
            'previous_end_date' => $previousEnd,
            'new_start_date' => $newStart->toDateString(),
            'new_end_date' => $newEnd->toDateString(),
            'duration_days' => $durationDays,
            'billing_cycle' => $lockedOrder->billing_cycle,
            'amount' => $lockedOrder->total_amount,
            'currency' => $lockedOrder->currency,
            'plan_snapshot' => $planSnapshot,
            'price_snapshot' => $priceSnapshot,
            'approved_by' => $actor?->getKey(),
            'approved_at' => now(),
        ]);

        $subscription->applyRenewalPeriod(
            $renewalType === 'restart' ? $newStart->toDateString() : null,
            $newEnd->toDateString(),
            $activatedAt,
        );

        SubscriptionAutoRenewal::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('is_enabled', true)
            ->update([
                'next_charge_at' => $newEnd->toDateString(),
                'attempt_count' => 0,
                'last_failure_reason' => null,
                'last_attempt_at' => null,
                'updated_at' => now(),
            ]);

        $this->auditLog->record(
            'subscription.renewed',
            $subscription,
            [
                'status' => $previousStatus->value,
                'start_date' => $previousStart,
                'end_date' => $previousEnd,
            ],
            [
                'status' => SubscriptionStatus::Active->value,
                'previous_status' => $previousStatus->value,
                'new_status' => SubscriptionStatus::Active->value,
                'renewal_type' => $renewalType,
                'renewal_id' => $renewal->getKey(),
                'house_id' => (string) $subscription->house_id,
                'subscription_order_id' => $lockedOrder->getKey(),
                'order_number' => $lockedOrder->order_number,
                'payment_id' => $payment?->getKey(),
                'transaction_id' => $payment?->transaction_id,
                'previous_start_date' => $previousStart,
                'previous_end_date' => $previousEnd,
                'start_date' => $newStart->toDateString(),
                'end_date' => $newEnd->toDateString(),
                'duration_days' => $durationDays,
                'billing_cycle' => $lockedOrder->billing_cycle,
                'amount' => $lockedOrder->total_amount,
                'currency' => $lockedOrder->currency,
            ],
            $actor,
        );

        $this->notifications->notifyHouseMembers(
            $lockedHouse,
            'subscription.renewed',
            'Subscription renewed',
            "Your subscription was renewed and is active until {$newEnd->toDateString()}.",
            [
                'entity_type' => 'renewal',
                'entity_id' => $renewal->getKey(),
                'renewal_id' => $renewal->getKey(),
                'subscription_id' => $subscription->getKey(),
                'end_date' => $newEnd->toDateString(),
                'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
            ],
            'subscription.renewed:'.$renewal->getKey(),
        );

        return $subscription->refresh();
    }

    /**
     * Expire active/trialing subscriptions whose inclusive end_date has passed.
     * When no House is supplied, every active House with overdue subscriptions is
     * processed in its own tenancy context.
     */
    public function expireOverdueSubscriptions(?House $house = null): int
    {
        if ($house !== null) {
            if (! $house->isActive()) {
                return 0;
            }

            return (int) $this->inHouseContext(
                $house,
                fn (): int => DB::transaction(
                    fn (): int => $this->expireForHouse($house),
                ),
            );
        }

        $houseIds = Subscription::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereIn('status', [
                SubscriptionStatus::Active->value,
                SubscriptionStatus::Trialing->value,
            ])
            ->whereNotNull('end_date')
            ->where('end_date', '<', now()->toDateString())
            ->distinct()
            ->pluck('house_id');

        $expired = 0;

        foreach ($houseIds as $houseId) {
            $overdueHouse = House::query()->find($houseId);

            if ($overdueHouse === null || ! $overdueHouse->isActive()) {
                continue;
            }

            $expired += (int) $this->inHouseContext(
                $overdueHouse,
                fn (): int => DB::transaction(
                    fn (): int => $this->expireForHouse($overdueHouse),
                ),
            );
        }

        return $expired;
    }

    /**
     * Latest subscription for dashboard display: a valid active/trialing
     * subscription when present, otherwise the most recent historical record.
     */
    public function currentForHouse(House $house): ?Subscription
    {
        if (! $house->isActive()) {
            return null;
        }

        /** @var Subscription|null $subscription */
        $subscription = $this->inHouseContext($house, function () use ($house): ?Subscription {
            DB::transaction(fn (): int => $this->expireForHouse($house));

            $active = Subscription::query()
                ->where('house_id', $house->getKey())
                ->whereIn('status', [
                    SubscriptionStatus::Active->value,
                    SubscriptionStatus::Trialing->value,
                ])
                ->orderByDesc('id')
                ->first();

            if ($active !== null) {
                return $active;
            }

            return Subscription::query()
                ->where('house_id', $house->getKey())
                ->orderByDesc('id')
                ->first();
        });

        return $subscription;
    }

    public function activeForHouse(House $house): ?Subscription
    {
        $subscription = $this->currentForHouse($house);

        return $subscription !== null && $subscription->hasAccess() ? $subscription : null;
    }

    public function transition(
        Subscription $subscription,
        SubscriptionStatus $target,
        ?User $actor = null,
    ): Subscription {
        $house = House::query()->findOrFail($subscription->house_id);

        if (! $house->isActive()) {
            throw SubscriptionException::houseInactive();
        }

        $event = match ($target) {
            SubscriptionStatus::Active => 'subscription.activated',
            SubscriptionStatus::Expired => 'subscription.expired',
            SubscriptionStatus::Cancelled => 'subscription.cancelled',
            SubscriptionStatus::Suspended => 'subscription.suspended',
            default => 'subscription.updated',
        };

        /** @var Subscription $updated */
        $updated = $this->inHouseContext($house, function () use ($subscription, $target, $actor, $event): Subscription {
            return DB::transaction(function () use ($subscription, $target, $actor, $event): Subscription {
                $locked = Subscription::query()
                    ->whereKey($subscription->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $current = $locked->statusEnum();

                if (! $current->canTransitionTo($target)) {
                    throw SubscriptionException::invalidTransition($current, $target);
                }

                return $this->applyTransition($locked, $target, $actor, $event);
            });
        });

        return $updated;
    }

    private function expireForHouse(House $house): int
    {
        $subscriptions = Subscription::query()
            ->where('house_id', $house->getKey())
            ->whereIn('status', [
                SubscriptionStatus::Active->value,
                SubscriptionStatus::Trialing->value,
            ])
            ->whereNotNull('end_date')
            ->where('end_date', '<', now()->toDateString())
            ->where(function ($query): void {
                $query->whereNull('grace_ends_at')
                    ->orWhereDate('grace_ends_at', '<', now()->toDateString());
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($subscriptions as $subscription) {
            $this->applyTransition(
                $subscription,
                SubscriptionStatus::Expired,
                null,
                'subscription.expired',
            );
        }

        return $subscriptions->count();
    }

    /**
     * @param  array<string, mixed>  $extraNew
     */
    private function applyTransition(
        Subscription $subscription,
        SubscriptionStatus $target,
        ?User $actor,
        string $event,
        array $extraNew = [],
    ): Subscription {
        $from = $subscription->statusEnum();

        $subscription->status = $target;

        if ($target === SubscriptionStatus::Cancelled && $subscription->cancelled_at === null) {
            $subscription->cancelled_at = now();
        }

        $subscription->save();

        $this->auditLog->record(
            $event,
            $subscription,
            ['status' => $from->value],
            array_merge([
                'status' => $target->value,
                'previous_status' => $from->value,
                'new_status' => $target->value,
                'house_id' => (string) $subscription->house_id,
                'subscription_order_id' => $subscription->subscription_order_id,
                'plan_id' => $subscription->plan_id,
                'start_date' => $this->dateString($subscription->start_date),
                'end_date' => $this->dateString($subscription->end_date),
                'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            ], $extraNew),
            $actor,
        );

        if ($target === SubscriptionStatus::Expired) {
            $house = House::query()->find($subscription->house_id);
            $endDate = $subscription->end_date?->format('Y-m-d');

            if ($house !== null && $house->isActive()) {
                $planName = is_array($subscription->plan_snapshot)
                    ? ($subscription->plan_snapshot['name'] ?? 'plan')
                    : 'plan';
                $members = $house->members()
                    ->where('users.is_active', true)
                    ->get();

                foreach ($members as $member) {
                    $this->notifications->sendOnce(
                        $member,
                        'subscription.expired',
                        'Subscription expired',
                        "Your subscription '{$planName}' has expired.",
                        [
                            'entity_type' => 'subscription',
                            'entity_id' => $subscription->getKey(),
                            'subscription_id' => $subscription->getKey(),
                            'end_date' => $endDate,
                            'action_url' => rtrim((string) config('app.url'), '/').'/billing/renewal',
                        ],
                        'subscription.expired:'.$subscription->getKey().':'.$endDate,
                        $house,
                    );
                }
            }

            if ($target === SubscriptionStatus::Suspended) {
                $house = House::query()->find($subscription->house_id);
                if ($house !== null) {
                    $suspendedPlanName = is_array($subscription->plan_snapshot)
                        ? ($subscription->plan_snapshot['name'] ?? 'plan')
                        : 'plan';
                    $this->notifications->notifyHouseMembers(
                        $house,
                        'subscription.suspended',
                        'Subscription suspended',
                        "Your subscription '{$suspendedPlanName}' has been suspended.",
                        [
                            'entity_type' => 'subscription',
                            'entity_id' => $subscription->getKey(),
                            'subscription_id' => $subscription->getKey(),
                            'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
                        ],
                        'subscription.suspended:'.$subscription->getKey(),
                    );
                }
            }
        }

        return $subscription;
    }

    private function dateString(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return (string) $date;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inHouseContext(House $house, Closure $callback): mixed
    {
        $previousHouse = tenancy()->initialized ? tenant() : null;
        $previousTeamId = getPermissionsTeamId();

        if (
            $previousHouse instanceof House
            && (string) $previousHouse->getTenantKey() === (string) $house->getKey()
        ) {
            setPermissionsTeamId($house->getKey());

            try {
                return $callback();
            } finally {
                setPermissionsTeamId($previousTeamId);
            }
        }

        if ($previousHouse !== null) {
            tenancy()->end();
        }

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            return $callback();
        } finally {
            setPermissionsTeamId($previousTeamId);
            tenancy()->end();

            if ($previousHouse instanceof House) {
                tenancy()->initialize($previousHouse);
            }
        }
    }
}
