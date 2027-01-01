<?php

namespace App\Models;

use App\Enums\GatewayCheckoutStatus;
use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'reference',
    'house_id',
    'subscription_order_id',
    'payment_gateway_id',
    'user_id',
    'amount',
    'currency',
    'status',
    'gateway_session_id',
    'gateway_transaction_id',
    'failure_reason',
    'attempt_number',
    'request_payload',
    'response_payload',
    'payment_submission_id',
    'initiated_at',
    'verified_at',
    'failed_at',
])]
class GatewayCheckout extends Model
{
    use BelongsToHouse;

    /**
     * Identity, order, and financial fields that cannot change after creation.
     */
    private const array IMMUTABLE_FIELDS = [
        'reference',
        'house_id',
        'subscription_order_id',
        'payment_gateway_id',
        'user_id',
        'amount',
        'currency',
        'attempt_number',
    ];

    protected $attributes = [
        'status' => 'pending',
        'currency' => 'BDT',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'status' => GatewayCheckoutStatus::class,
            'attempt_number' => 'integer',
            'request_payload' => 'array',
            'response_payload' => 'array',
            'initiated_at' => 'datetime',
            'verified_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $checkout): void {
            $original = $checkout->getRawOriginal('status');
            $current = $original instanceof GatewayCheckoutStatus
                ? $original
                : ($original !== null ? GatewayCheckoutStatus::from((string) $original) : null);

            if ($current !== null && $current->isTerminal()) {
                throw new LogicException(
                    "Gateway checkouts with status {$current->value} cannot be modified.",
                );
            }

            if ($checkout->isDirty(self::IMMUTABLE_FIELDS)) {
                throw new LogicException(
                    'Gateway checkout amounts, references, and order links are immutable.',
                );
            }

            if ($checkout->isDirty('status')) {
                $target = $checkout->status instanceof GatewayCheckoutStatus
                    ? $checkout->status
                    : GatewayCheckoutStatus::from((string) $checkout->status);

                if ($current !== null && ! $current->canTransitionTo($target)) {
                    throw new LogicException(
                        "Gateway checkout status cannot transition from {$current->value} to {$target->value}.",
                    );
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Gateway checkouts cannot be deleted.');
        });
    }

    public function statusEnum(): GatewayCheckoutStatus
    {
        return $this->status instanceof GatewayCheckoutStatus
            ? $this->status
            : GatewayCheckoutStatus::from((string) $this->status);
    }

    public function isPending(): bool
    {
        return $this->statusEnum() === GatewayCheckoutStatus::Pending;
    }

    public function isSucceeded(): bool
    {
        return $this->statusEnum() === GatewayCheckoutStatus::Succeeded;
    }

    /**
     * @return BelongsTo<SubscriptionOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /**
     * @return BelongsTo<PaymentGateway, $this>
     */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    /**
     * @return BelongsTo<PaymentSubmission, $this>
     */
    public function paymentSubmission(): BelongsTo
    {
        return $this->belongsTo(PaymentSubmission::class, 'payment_submission_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
