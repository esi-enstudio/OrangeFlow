<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;

trait FormatsSubscriptionPayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function subscriptionPayload(Subscription $subscription): array
    {
        $status = $subscription->status instanceof SubscriptionStatus
            ? $subscription->status
            : SubscriptionStatus::from((string) $subscription->status);
        $planSnapshot = is_array($subscription->plan_snapshot) ? $subscription->plan_snapshot : [];
        $priceSnapshot = is_array($subscription->price_snapshot) ? $subscription->price_snapshot : [];
        $accessible = $subscription->hasAccess();
        $features = $this->normalizedSubscriptionFeatures($subscription);

        return [
            'id' => $subscription->getKey(),
            'house_id' => (string) $subscription->house_id,
            'order_id' => $subscription->subscription_order_id,
            'plan' => [
                'id' => $planSnapshot['id'] ?? $subscription->plan_id,
                'name' => $planSnapshot['name'] ?? null,
                'slug' => $planSnapshot['slug'] ?? null,
                'description' => $planSnapshot['description'] ?? null,
            ],
            'billing_cycle' => $subscription->billing_cycle,
            'duration_days' => $subscription->duration_days,
            'status' => $status->value,
            'status_label' => $status->label(),
            'start_date' => $this->dateString($subscription->start_date),
            'end_date' => $this->dateString($subscription->end_date),
            'grace_ends_at' => $this->dateString($subscription->grace_ends_at),
            'activated_at' => $subscription->activated_at?->toIso8601String(),
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'remaining_days' => $subscription->remainingDays(),
            'is_active' => $accessible,
            'currency' => $subscription->currency,
            'features' => $accessible ? $features : [],
            'plan_features' => $features,
            'limits' => (object) $subscription->limits(),
            'plan_snapshot' => $planSnapshot,
            'price_snapshot' => $priceSnapshot,
            'created_at' => $subscription->created_at?->toIso8601String(),
            'updated_at' => $subscription->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{id: mixed, name: mixed, slug: mixed, description: mixed}>
     */
    protected function normalizedSubscriptionFeatures(Subscription $subscription): array
    {
        return array_values(array_map(
            static fn (array $feature): array => [
                'id' => $feature['id'] ?? null,
                'name' => $feature['name'] ?? null,
                'slug' => $feature['slug'] ?? null,
                'description' => $feature['description'] ?? null,
            ],
            $subscription->features(),
        ));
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
}
