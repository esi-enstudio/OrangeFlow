<?php

namespace Database\Factories;

use App\Enums\PaymentMethodType;
use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentMethod>
 */
class PaymentMethodFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'payment_type' => PaymentMethodType::Bkash,
            'account_number' => '017'.fake()->numerify('########'),
            'account_type' => 'Personal',
            'instructions' => fake()->sentence(),
            'logo_path' => null,
            'is_active' => true,
        ];
    }
}
