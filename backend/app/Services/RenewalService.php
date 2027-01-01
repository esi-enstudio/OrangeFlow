<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Exceptions\RenewalException;
use App\Exceptions\SubscriptionException;
use App\Models\House;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class RenewalService
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * @return array{checkout: array<string, mixed>, renewal: array<string, mixed>}
     */
    public function preview(
        Subscription $subscription,
        string $billingCycle,
        ?string $couponCode,
        House $house,
    ): array {
        $current = $this->assertRenewable($subscription, $house);
        $checkout = $this->checkout->preview($current->plan_id, $billingCycle, $couponCode);

        return [
            'checkout' => $checkout,
            'renewal' => $this->renewalSummary($current, (int) $checkout['duration_days']),
        ];
    }

    public function confirm(
        Subscription $subscription,
        string $billingCycle,
        ?string $couponCode,
        User $actor,
        House $house,
    ): SubscriptionOrder {
        $current = $this->assertRenewable($subscription, $house);

        return $this->checkout->confirmRenewal(
            $current,
            $billingCycle,
            $couponCode,
            $actor,
            $house,
        );
    }

    public function paginate(House $house, int $perPage = 20): LengthAwarePaginator
    {
        return SubscriptionRenewal::query()
            ->where('house_id', $house->getKey())
            ->with(['order', 'payment', 'approvedBy'])
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function assertRenewable(Subscription $subscription, House $house): Subscription
    {
        if (! $house->isActive()) {
            throw SubscriptionException::houseInactive();
        }

        $current = $this->subscriptions->currentForHouse($house);

        if ($current === null || (int) $current->getKey() !== (int) $subscription->getKey()) {
            throw RenewalException::notCurrent();
        }

        $status = $current->statusEnum();

        if (! in_array($status, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
            SubscriptionStatus::Expired,
        ], true)) {
            throw RenewalException::notRenewable($status);
        }

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function renewalSummary(Subscription $subscription, int $durationDays): array
    {
        $status = $subscription->statusEnum();
        $today = now()->startOfDay();
        $durationDays = max(1, $durationDays);
        $endDate = $subscription->end_date?->copy()->startOfDay();
        $isActiveWindow = $status->grantsAccess()
            && $endDate !== null
            && $today->lessThanOrEqualTo($endDate);

        if ($isActiveWindow) {
            $mode = 'extension';
            $start = $endDate->copy()->addDay()->startOfDay();
        } else {
            $mode = 'restart';
            $start = $today->copy();
        }

        $end = $start->copy()->addDays($durationDays - 1);

        return [
            'subscription_id' => $subscription->getKey(),
            'mode' => $mode,
            'current_status' => $status->value,
            'current_status_label' => $status->label(),
            'current_start_date' => $subscription->start_date?->format('Y-m-d'),
            'current_end_date' => $subscription->end_date?->format('Y-m-d'),
            'estimated_start_date' => $start->toDateString(),
            'estimated_end_date' => $end->toDateString(),
            'starts_on_approval' => $mode === 'restart',
            'remaining_days' => $subscription->remainingDays(),
        ];
    }
}
