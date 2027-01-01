<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentSubmission;
use App\Models\SubscriptionOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PaymentSubmission>
 */
class PaymentSubmissionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $method = PaymentMethod::factory()->create();

        return [
            'house_id' => (string) fake()->uuid(),
            'subscription_order_id' => SubscriptionOrder::factory(),
            'payment_method_id' => $method->getKey(),
            'user_id' => null,
            'status' => PaymentStatus::PendingVerification,
            'currency' => 'BDT',
            'amount' => '1000.00',
            'sender_number' => '01712345678',
            'transaction_id' => Str::upper(Str::random(12)),
            'payment_date' => now()->toDateString(),
            'note' => null,
            'proof_path' => null,
            'proof_size' => null,
            'proof_mime' => null,
            'payment_method_snapshot' => [
                'id' => $method->getKey(),
                'name' => $method->name,
                'payment_type' => $method->payment_type->value,
                'payment_type_label' => $method->payment_type->label(),
                'account_number' => $method->account_number,
                'account_type' => $method->account_type,
                'instructions' => $method->instructions,
                'logo_url' => null,
                'requires_sender_number' => $method->requiresSenderNumber(),
            ],
        ];
    }
}
