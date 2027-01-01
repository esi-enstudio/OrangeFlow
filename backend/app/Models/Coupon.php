<?php

namespace App\Models;

use App\Enums\CouponDiscountType;
use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'code',
    'description',
    'discount_type',
    'discount_value',
    'max_discount_amount',
    'min_purchase_amount',
    'valid_from',
    'valid_until',
    'is_active',
])]
class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory;

    protected $attributes = [
        'discount_type' => 'fixed',
        'min_purchase_amount' => '0.00',
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_type' => CouponDiscountType::class,
            'discount_value' => 'decimal:2',
            'max_discount_amount' => 'decimal:2',
            'min_purchase_amount' => 'decimal:2',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<SubscriptionOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(SubscriptionOrder::class);
    }
}
