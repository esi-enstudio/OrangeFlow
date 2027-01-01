<?php

namespace Database\Factories;

use App\Enums\GatewayMode;
use App\Models\PaymentGateway;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PaymentGateway>
 */
class PaymentGatewayFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = 'gateway-'.Str::lower(Str::random(8));

        return [
            'name' => 'SSLCommerz',
            'slug' => $slug,
            'driver' => 'sslcommerz',
            'merchant_id' => 'MERCHANT-'.Str::upper(Str::random(6)),
            'credentials' => [
                'store_id' => 'testbox',
                'store_password' => 'testbox@ssl',
            ],
            'mode' => GatewayMode::Sandbox,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
