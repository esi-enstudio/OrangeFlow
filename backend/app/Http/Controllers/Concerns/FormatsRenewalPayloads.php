<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\SubscriptionStatus;
use App\Models\SubscriptionRenewal;

trait FormatsRenewalPayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function renewalPayload(SubscriptionRenewal $renewal): array
    {
        $planSnapshot = is_array($renewal->plan_snapshot) ? $renewal->plan_snapshot : [];
        $previousStatus = SubscriptionStatus::from((string) $renewal->previous_status);
        $order = $renewal->relationLoaded('order') ? $renewal->order : null;
        $payment = $renewal->relationLoaded('payment') ? $renewal->payment : null;
        $approver = $renewal->relationLoaded('approvedBy') ? $renewal->approvedBy : null;

        return [
            'id' => $renewal->getKey(),
            'subscription_id' => $renewal->subscription_id,
            'order_id' => $renewal->subscription_order_id,
            'order_number' => $order?->order_number,
            'payment_id' => $renewal->payment_id,
            'transaction_id' => $payment?->transaction_id,
            'renewal_type' => $renewal->renewal_type,
            'previous_status' => $previousStatus->value,
            'previous_status_label' => $previousStatus->label(),
            'previous_start_date' => $this->dateString($renewal->previous_start_date),
            'previous_end_date' => $this->dateString($renewal->previous_end_date),
            'new_start_date' => $this->dateString($renewal->new_start_date),
            'new_end_date' => $this->dateString($renewal->new_end_date),
            'duration_days' => $renewal->duration_days,
            'billing_cycle' => $renewal->billing_cycle,
            'amount' => $renewal->amount,
            'currency' => $renewal->currency,
            'plan' => [
                'id' => $planSnapshot['id'] ?? null,
                'name' => $planSnapshot['name'] ?? null,
                'slug' => $planSnapshot['slug'] ?? null,
            ],
            'plan_snapshot' => $planSnapshot,
            'price_snapshot' => $renewal->price_snapshot ?? [],
            'approved_by' => $approver === null ? null : [
                'id' => $approver->getKey(),
                'name' => $approver->name,
            ],
            'approved_at' => $renewal->approved_at?->toIso8601String(),
            'created_at' => $renewal->created_at?->toIso8601String(),
        ];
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
