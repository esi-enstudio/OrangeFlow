<?php

namespace Database\Factories;

use App\Enums\CouponDiscountType;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => Str::upper(fake()->unique()->bothify('SAVE##??')),
            'description' => fake()->sentence(),
            'discount_type' => CouponDiscountType::Fixed,
            'discount_value' => '100.00',
            'max_discount_amount' => null,
            'min_purchase_amount' => '0.00',
            'valid_from' => null,
            'valid_until' => null,
            'is_active' => true,
        ];
    }
}
