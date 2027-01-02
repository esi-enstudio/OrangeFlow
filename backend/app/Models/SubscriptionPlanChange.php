<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHouse;
use App\Models\Scopes\UserHouseScope;
use Database\Factories\SubscriptionPlanChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'house_id',
    'subscription_id',
    'subscription_order_id',
    'payment_id',
    'change_type',
    'status',
    'old_plan_id',
    'old_plan_snapshot',
    'old_price_snapshot',
    'new_plan_id',
    'new_plan_snapshot',
    'new_price_snapshot',
    'old_billing_cycle',
    'new_billing_cycle',
    'old_duration_days',
    'new_duration_days',
    'effective_date',
    'credit_amount',
    'charge_amount',
    'currency',
    'reason',
    'created_by',
    'approved_by',
    'approved_at',
    'cancelled_by',
    'cancelled_at',
])]
class SubscriptionPlanChange extends Model
{
    /** @use HasFactory<SubscriptionPlanChangeFactory> */
    use BelongsToHouse, HasFactory;

    public const TYPE_UPGRADE = 'upgrade';

    public const TYPE_DOWNGRADE = 'downgrade';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REJECTED = 'rejected';

    private bool $controlledMutation = false;

    private const array IMMUTABLE_FIELDS = [
        'house_id',
        'subscription_id',
        'change_type',
        'old_plan_id',
        'old_plan_snapshot',
        'old_price_snapshot',
        'new_plan_id',
        'new_plan_snapshot',
        'new_price_snapshot',
        'old_billing_cycle',
        'new_billing_cycle',
        'old_duration_days',
        'new_duration_days',
        'effective_date',
        'credit_amount',
        'charge_amount',
        'currency',
        'reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'old_duration_days' => 'integer',
            'new_duration_days' => 'integer',
            'credit_amount' => 'decimal:2',
            'charge_amount' => 'decimal:2',
            'old_plan_snapshot' => 'array',
            'old_price_snapshot' => 'array',
            'new_plan_snapshot' => 'array',
            'new_price_snapshot' => 'array',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $change): void {
            if (! $change->controlledMutation
                && $change->isDirty(['subscription_order_id', 'payment_id', 'approved_by', 'approved_at', 'cancelled_by', 'cancelled_at'])) {
                throw new LogicException('Plan-change metadata can only change through controlled service methods.');
            }

            if ($change->isDirty(self::IMMUTABLE_FIELDS)) {
                throw new LogicException('Plan-change identity, pricing, and snapshots are immutable.');
            }

            $current = (string) $change->getRawOriginal('status');
            $target = (string) $change->status;

            if (! $change->isDirty('status')) {
                if (! $change->controlledMutation
                    && $change->isDirty(['approved_by', 'approved_at', 'cancelled_by', 'cancelled_at'])) {
                    throw new LogicException('Plan-change metadata can only change with a controlled status transition.');
                }

                return;
            }

            $allowed = match ($current) {
                self::STATUS_PENDING_PAYMENT => [self::STATUS_APPLIED, self::STATUS_REJECTED, self::STATUS_CANCELLED],
                self::STATUS_SCHEDULED => [self::STATUS_APPLIED, self::STATUS_CANCELLED],
                default => [],
            };

            if (! in_array($target, $allowed, true)) {
                throw new LogicException("Plan change cannot transition from {$current} to {$target}.");
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Plan-change history cannot be deleted.');
        });
    }

    public function linkOrder(int $orderId): bool
    {
        if ($this->subscription_order_id !== null) {
            throw new LogicException('Plan-change order reference is already set.');
        }

        $this->controlledMutation = true;

        try {
            $this->subscription_order_id = $orderId;

            return $this->save();
        } finally {
            $this->controlledMutation = false;
        }
    }

    public function setPayment(int $paymentId, ?User $actor = null): bool
    {
        $this->controlledMutation = true;

        try {
            $this->payment_id = $paymentId;
            $this->approved_by = $actor?->getKey();
            $this->approved_at = now();

            return $this->save();
        } finally {
            $this->controlledMutation = false;
        }
    }

    public function markApplied(?User $actor = null, ?PaymentSubmission $payment = null): bool
    {
        $this->controlledMutation = true;

        try {
            $this->status = self::STATUS_APPLIED;
            $this->payment_id = $payment?->getKey();
            $this->approved_by = $actor?->getKey();
            $this->approved_at = now();

            return $this->save();
        } finally {
            $this->controlledMutation = false;
        }
    }

    public function markRejected(?User $actor = null): bool
    {
        $this->controlledMutation = true;

        try {
            $this->status = self::STATUS_REJECTED;
            $this->approved_by = $actor?->getKey();
            $this->approved_at = now();

            return $this->save();
        } finally {
            $this->controlledMutation = false;
        }
    }

    public function markCancelled(?User $actor = null): bool
    {
        if (! in_array($this->status, [self::STATUS_SCHEDULED, self::STATUS_PENDING_PAYMENT], true)) {
            throw new LogicException('Only pending upgrades or scheduled downgrades can be cancelled.');
        }

        $this->controlledMutation = true;

        try {
            $this->status = self::STATUS_CANCELLED;
            $this->cancelled_by = $actor?->getKey();
            $this->cancelled_at = now();

            return $this->save();
        } finally {
            $this->controlledMutation = false;
        }
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(PaymentSubmission::class, 'payment_id');
    }

    public function oldPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'old_plan_id');
    }

    public function newPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'new_plan_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')
            ->withoutGlobalScope(UserHouseScope::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')
            ->withoutGlobalScope(UserHouseScope::class);
    }
}
