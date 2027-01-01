<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'house_id',
    'subscription_id',
    'payment_gateway_id',
    'gateway_payment_token_id',
    'is_enabled',
    'next_charge_at',
    'attempt_count',
    'last_attempt_at',
    'last_failure_reason',
    'created_by',
])]
class SubscriptionAutoRenewal extends Model
{
    use BelongsToHouse;

    protected $attributes = [
        'is_enabled' => true,
        'attempt_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'next_charge_at' => 'date',
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return BelongsTo<PaymentGateway, $this>
     */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    /**
     * @return BelongsTo<GatewayPaymentToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(GatewayPaymentToken::class, 'gateway_payment_token_id');
    }
}
