<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\SubscriptionOrderStatus;
use App\Models\SubscriptionOrder;
use App\Support\Money;

trait FormatsOrderPayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function orderPayload(SubscriptionOrder $order, bool $detailed = false): array
    {
        $planSnapshot = $order->plan_snapshot ?? [];
        $status = $order->status instanceof SubscriptionOrderStatus
            ? $order->status
            : SubscriptionOrderStatus::from((string) $order->status);

        $payload = [
            'id' => $order->getKey(),
            'order_number' => $order->order_number,
            'status' => $status->value,
            'status_label' => $status->label(),
            'order_type' => $order->order_type ?? SubscriptionOrder::TYPE_NEW,
            'renewal_subscription_id' => $order->renewal_subscription_id,
            'house_id' => (string) $order->house_id,
            'plan' => [
                'id' => $planSnapshot['id'] ?? $order->plan_id,
                'name' => $planSnapshot['name'] ?? null,
                'slug' => $planSnapshot['slug'] ?? null,
                'description' => $planSnapshot['description'] ?? null,
            ],
            'billing_cycle' => $order->billing_cycle,
            'duration_days' => $order->duration_days,
            'plan_price' => $order->plan_price,
            'plan_discount' => $order->plan_discount,
            'subtotal' => $order->subtotal,
            'coupon_code' => $order->coupon_code,
            'coupon_discount' => $order->coupon_discount,
            'total_discount' => Money::add($order->plan_discount, $order->coupon_discount),
            'tax_amount' => $order->tax_amount,
            'total' => $order->total_amount,
            'currency' => $order->currency,
            'order_date' => $order->created_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'expires_at' => $order->expires_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];

        if ($detailed) {
            $limits = $planSnapshot['limits'] ?? [];
            $snapshot = $planSnapshot;

            if ($limits === []) {
                $limits = (object) [];
                $snapshot['limits'] = (object) [];
            }

            $payload['plan']['features'] = $planSnapshot['features'] ?? [];
            $payload['plan']['limits'] = $limits;
            $payload['plan_snapshot'] = $snapshot;
            $payload['pricing_snapshot'] = $order->pricing_snapshot ?? [];
        }

        return $payload;
    }
}
