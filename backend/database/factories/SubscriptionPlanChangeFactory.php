<?php

namespace Database\Factories;

use App\Models\Plan;
use App\Models\SubscriptionPlanChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionPlanChange>
 */
class SubscriptionPlanChangeFactory extends Factory
{
    public function definition(): array
    {
        $oldPlan = Plan::factory()->create(['display_order' => 1]);
        $newPlan = Plan::factory()->create(['display_order' => 2]);

        return [
            'house_id' => fake()->uuid(),
            'subscription_id' => 1,
            'subscription_order_id' => null,
            'payment_id' => null,
            'change_type' => SubscriptionPlanChange::TYPE_UPGRADE,
            'status' => SubscriptionPlanChange::STATUS_PENDING_PAYMENT,
            'old_plan_id' => $oldPlan->id,
            'old_plan_snapshot' => ['id' => $oldPlan->id],
            'old_price_snapshot' => ['total' => '1000.00'],
            'new_plan_id' => $newPlan->id,
            'new_plan_snapshot' => ['id' => $newPlan->id],
            'new_price_snapshot' => ['total' => '1500.00'],
            'old_billing_cycle' => 'monthly',
            'new_billing_cycle' => 'monthly',
            'old_duration_days' => 30,
            'new_duration_days' => 30,
            'effective_date' => null,
            'credit_amount' => '0.00',
            'charge_amount' => '1500.00',
            'currency' => 'BDT',
        ];
    }
}
