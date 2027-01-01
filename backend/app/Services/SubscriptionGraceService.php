<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\User;
use LogicException;

class SubscriptionGraceService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Apply the configured failure grace window to a subscription. The grace
     * window ends at end_date + grace_period_days, so repeated failures never
     * extend access beyond that capped date.
     */
    public function applyForSubscription(
        Subscription $subscription,
        string $reason,
        ?User $actor = null,
    ): ?string {
        $days = (int) config('billing.gateways.grace_period_days', 3);

        if ($days <= 0) {
            return null;
        }

        $status = $subscription->statusEnum();

        if (! in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            return null;
        }

        if ($subscription->end_date === null) {
            return null;
        }

        $today = now()->startOfDay();
        $endDate = $subscription->end_date->copy()->startOfDay();
        $until = $endDate->copy()->addDays($days);

        if ($until->lt($today)) {
            return null;
        }

        $previousGrace = $subscription->grace_ends_at?->format('Y-m-d');

        if ($previousGrace !== null && $subscription->grace_ends_at->copy()->startOfDay()->gte($until)) {
            return $previousGrace;
        }

        try {
            $subscription->applyGracePeriod($until->toDateString());
        } catch (LogicException) {
            return null;
        }

        $this->auditLog->record(
            'subscription.grace_applied',
            $subscription,
            ['grace_ends_at' => $previousGrace],
            [
                'grace_ends_at' => $subscription->grace_ends_at?->format('Y-m-d'),
                'house_id' => (string) $subscription->house_id,
                'subscription_id' => $subscription->getKey(),
                'end_date' => $subscription->end_date?->format('Y-m-d'),
                'grace_period_days' => $days,
                'reason' => $reason,
            ],
            $actor,
        );

        return $subscription->grace_ends_at?->format('Y-m-d');
    }

    /**
     * Apply grace for a failed renewal/auto-renewal order.
     */
    public function applyForOrder(
        SubscriptionOrder $order,
        string $reason,
        ?User $actor = null,
    ): ?string {
        if (! $order->isRenewal() || $order->renewal_subscription_id === null) {
            return null;
        }

        $subscription = Subscription::query()
            ->whereKey($order->renewal_subscription_id)
            ->where('house_id', $order->house_id)
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            return null;
        }

        return $this->applyForSubscription($subscription, $reason, $actor);
    }
}
