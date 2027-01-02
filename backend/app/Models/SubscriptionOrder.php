<?php

namespace App\Models;

use App\Enums\SubscriptionOrderStatus;
use App\Models\Concerns\BelongsToHouse;
use Database\Factories\SubscriptionOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'order_number',
    'house_id',
    'user_id',
    'plan_id',
    'plan_price_id',
    'coupon_id',
    'status',
    'order_type',
    'renewal_subscription_id',
    'plan_change_id',
    'billing_cycle',
    'duration_days',
    'currency',
    'plan_price',
    'plan_discount',
    'subtotal',
    'coupon_code',
    'coupon_discount',
    'tax_amount',
    'total_amount',
    'expires_at',
    'plan_snapshot',
    'pricing_snapshot',
])]
class SubscriptionOrder extends Model
{
    /** @use HasFactory<SubscriptionOrderFactory> */
    use BelongsToHouse, HasFactory;

    public const TYPE_NEW = 'new';

    public const TYPE_RENEWAL = 'renewal';

    public const TYPE_PLAN_CHANGE = 'plan_change';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_PAYMENT_SUBMITTED = 'payment_submitted';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    /**
     * Financial, identity, order-date, and snapshot fields that can never change after creation.
     */
    private const array IMMUTABLE_FIELDS = [
        'order_number',
        'house_id',
        'user_id',
        'plan_id',
        'plan_price_id',
        'coupon_id',
        'order_type',
        'renewal_subscription_id',
        'plan_change_id',
        'billing_cycle',
        'duration_days',
        'currency',
        'plan_price',
        'plan_discount',
        'subtotal',
        'coupon_code',
        'coupon_discount',
        'tax_amount',
        'total_amount',
        'expires_at',
        'plan_snapshot',
        'pricing_snapshot',
        'created_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING_PAYMENT,
        'order_type' => self::TYPE_NEW,
        'currency' => 'BDT',
        'plan_discount' => '0.00',
        'coupon_discount' => '0.00',
        'tax_amount' => '0.00',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionOrderStatus::class,
            'duration_days' => 'integer',
            'plan_price' => 'decimal:2',
            'plan_discount' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'coupon_discount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'plan_snapshot' => 'array',
            'pricing_snapshot' => 'array',
        ];
    }

    public static function expiryHours(): int
    {
        return max(1, (int) config('billing.order_expiry_hours', 24));
    }

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            if ($order->status === null) {
                $order->status = SubscriptionOrderStatus::PendingPayment;
            }

            if ($order->order_type === null) {
                $order->order_type = self::TYPE_NEW;
            }

            if ($order->expires_at === null) {
                $order->expires_at = now()->addHours(self::expiryHours());
            }
        });

        static::updating(function (self $order): void {
            $originalStatus = $order->getRawOriginal('status');
            $currentStatus = is_string($originalStatus)
                ? SubscriptionOrderStatus::from($originalStatus)
                : SubscriptionOrderStatus::PendingPayment;

            if ($currentStatus->isTerminal()) {
                throw new LogicException(
                    "Orders with status {$currentStatus->value} cannot be modified.",
                );
            }

            if ($order->isDirty(self::IMMUTABLE_FIELDS)) {
                throw new LogicException(
                    'Subscription order amounts, pricing, and snapshots are immutable.',
                );
            }

            if ($order->isDirty('status')) {
                $targetStatus = $order->status instanceof SubscriptionOrderStatus
                    ? $order->status
                    : SubscriptionOrderStatus::from((string) $order->status);

                if (! $currentStatus->canTransitionTo($targetStatus)) {
                    throw new LogicException(
                        "Order status cannot transition from {$currentStatus->value} to {$targetStatus->value}.",
                    );
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Subscription orders cannot be deleted.');
        });
    }

    public function isOverdue(): bool
    {
        return $this->status === SubscriptionOrderStatus::PendingPayment
            && $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function isRenewal(): bool
    {
        return $this->order_type === self::TYPE_RENEWAL || $this->renewal_subscription_id !== null;
    }

    public function isPlanChange(): bool
    {
        return $this->order_type === self::TYPE_PLAN_CHANGE || $this->plan_change_id !== null;
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function renewalSubscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'renewal_subscription_id');
    }

    public function planChange(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanChange::class, 'plan_change_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<PlanPrice, $this>
     */
    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class);
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
