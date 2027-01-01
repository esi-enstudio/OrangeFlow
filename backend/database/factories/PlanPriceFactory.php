<?php

namespace Database\Factories;

use App\Enums\BillingCycle;
use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanPrice>
 */
class PlanPriceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'billing_cycle' => BillingCycle::Monthly,
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
            'version' => 1,
            'is_current' => true,
        ];
    }
}
