<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\SubscriptionOrderStatus;
use App\Models\SubscriptionPlanChange;
use App\Support\PlanLimitWarnings;

trait FormatsPlanChangePayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function planChangePayload(SubscriptionPlanChange $change): array
    {
        $oldSnapshot = is_array($change->old_plan_snapshot) ? $change->old_plan_snapshot : [];
        $newSnapshot = is_array($change->new_plan_snapshot) ? $change->new_plan_snapshot : [];
        $order = $change->order;
        $orderStatus = $order?->status;
        $orderStatusValue = $orderStatus instanceof SubscriptionOrderStatus
            ? $orderStatus->value
            : ($orderStatus !== null ? (string) $orderStatus : null);

        return [
            'id' => $change->getKey(),
            'subscription_id' => $change->subscription_id,
            'order_id' => $change->subscription_order_id,
            'order_number' => $order?->order_number,
            'order_status' => $orderStatusValue,
            'payment_id' => $change->payment_id,
            'change_type' => $change->change_type,
            'status' => $change->status,
            'old_plan_id' => $change->old_plan_id,
            'new_plan_id' => $change->new_plan_id,
            'old_plan' => [
                'id' => $change->old_plan_id,
                'name' => $oldSnapshot['name'] ?? null,
                'slug' => $oldSnapshot['slug'] ?? null,
            ],
            'new_plan' => [
                'id' => $change->new_plan_id,
                'name' => $newSnapshot['name'] ?? null,
                'slug' => $newSnapshot['slug'] ?? null,
            ],
            'old_billing_cycle' => $change->old_billing_cycle,
            'new_billing_cycle' => $change->new_billing_cycle,
            'old_duration_days' => $change->old_duration_days,
            'new_duration_days' => $change->new_duration_days,
            'effective_date' => $change->effective_date?->toDateString(),
            'credit_amount' => (string) $change->credit_amount,
            'charge_amount' => (string) $change->charge_amount,
            'currency' => $change->currency,
            'reason' => $change->reason,
            'limit_warnings' => PlanLimitWarnings::compare(
                $this->snapshotLimits($oldSnapshot),
                $this->snapshotLimits($newSnapshot),
            ),
            'usage_comparison_available' => false,
            'approved_at' => $change->approved_at?->toIso8601String(),
            'cancelled_at' => $change->cancelled_at?->toIso8601String(),
            'created_at' => $change->created_at?->toIso8601String(),
            'updated_at' => $change->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function snapshotLimits(array $snapshot): array
    {
        $limits = $snapshot['limits'] ?? [];

        if (is_object($limits)) {
            $limits = (array) $limits;
        }

        return is_array($limits) ? $limits : [];
    }
}
