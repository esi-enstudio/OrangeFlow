<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'house_id',
    'payment_gateway_id',
    'subscription_id',
    'fingerprint',
    'token',
    'label',
    'is_active',
    'created_by',
])]
class GatewayPaymentToken extends Model
{
    use BelongsToHouse;

    /**
     * Saved gateway tokens are encrypted at rest and never serialized.
     */
    protected $hidden = [
        'token',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public static function fingerprintFor(string $gatewaySlug, string $token): string
    {
        return hash('sha256', $gatewaySlug.'|'.$token);
    }

    /**
     * @return BelongsTo<PaymentGateway, $this>
     */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
