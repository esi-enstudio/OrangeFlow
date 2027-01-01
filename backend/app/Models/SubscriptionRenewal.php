<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHouse;
use App\Models\Scopes\UserHouseScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'house_id',
    'subscription_id',
    'subscription_order_id',
    'payment_id',
    'renewal_type',
    'previous_status',
    'previous_start_date',
    'previous_end_date',
    'new_start_date',
    'new_end_date',
    'duration_days',
    'billing_cycle',
    'amount',
    'currency',
    'plan_snapshot',
    'price_snapshot',
    'approved_by',
    'approved_at',
])]
class SubscriptionRenewal extends Model
{
    use BelongsToHouse;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous_start_date' => 'date',
            'previous_end_date' => 'date',
            'new_start_date' => 'date',
            'new_end_date' => 'date',
            'duration_days' => 'integer',
            'amount' => 'decimal:2',
            'plan_snapshot' => 'array',
            'price_snapshot' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Subscription renewal records are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Subscription renewal records cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return BelongsTo<SubscriptionOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /**
     * @return BelongsTo<PaymentSubmission, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PaymentSubmission::class, 'payment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')
            ->withoutGlobalScope(UserHouseScope::class);
    }
}
