<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Support\Money;
use Database\Factories\PlanPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['plan_id', 'billing_cycle', 'price', 'discount', 'duration_days', 'version', 'is_current'])]
class PlanPrice extends Model
{
    /** @use HasFactory<PlanPriceFactory> */
    use HasFactory;

    private const array IMMUTABLE_FIELDS = [
        'plan_id',
        'billing_cycle',
        'price',
        'discount',
        'duration_days',
        'version',
    ];

    protected $attributes = [
        'discount' => '0.00',
        'version' => 1,
        'is_current' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'price' => 'decimal:2',
            'discount' => 'decimal:2',
            'duration_days' => 'integer',
            'version' => 'integer',
            'is_current' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PlanPrice $price): void {
            if ($price->isDirty(self::IMMUTABLE_FIELDS)) {
                throw new LogicException(
                    'Plan price records are immutable; create a new price version instead.',
                );
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Plan price records cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function finalPrice(): string
    {
        return Money::subtract((string) $this->price, (string) $this->discount);
    }
}
