<?php

namespace Database\Factories;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionOrderStatus;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\SubscriptionOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SubscriptionOrder>
 */
class SubscriptionOrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plan = Plan::factory()->create();
        $price = PlanPrice::factory()->create(['plan_id' => $plan->getKey()]);
        $billingCycle = BillingCycle::Monthly;

        return [
            'order_number' => 'SO-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
            'house_id' => (string) fake()->uuid(),
            'user_id' => null,
            'plan_id' => $plan->getKey(),
            'plan_price_id' => $price->getKey(),
            'coupon_id' => null,
            'status' => SubscriptionOrderStatus::PendingPayment,
            'billing_cycle' => $billingCycle->value,
            'duration_days' => 30,
            'currency' => 'BDT',
            'plan_price' => $price->price,
            'plan_discount' => $price->discount,
            'subtotal' => bcsub((string) $price->price, (string) $price->discount, 2),
            'coupon_code' => null,
            'coupon_discount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => bcsub((string) $price->price, (string) $price->discount, 2),
            'expires_at' => now()->addHours(SubscriptionOrder::expiryHours()),
            'plan_snapshot' => [
                'id' => $plan->getKey(),
                'name' => $plan->name,
                'slug' => $plan->slug,
                'description' => $plan->description,
                'features' => [],
                'limits' => [],
            ],
            'pricing_snapshot' => [
                'plan_price_id' => $price->getKey(),
                'price_version' => $price->version,
                'billing_cycle' => $billingCycle->value,
                'plan_price' => $price->price,
                'plan_discount' => $price->discount,
                'duration_days' => 30,
                'coupon' => null,
                'subtotal' => bcsub((string) $price->price, (string) $price->discount, 2),
                'coupon_discount' => '0.00',
                'tax_amount' => '0.00',
                'total' => bcsub((string) $price->price, (string) $price->discount, 2),
            ],
        ];
    }
}
