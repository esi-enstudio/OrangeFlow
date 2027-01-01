<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToHouse;
use App\Models\Scopes\UserHouseScope;
use Database\Factories\PaymentSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'house_id',
    'subscription_order_id',
    'payment_method_id',
    'channel',
    'payment_gateway_id',
    'user_id',
    'status',
    'currency',
    'amount',
    'sender_number',
    'transaction_id',
    'payment_date',
    'note',
    'proof_path',
    'proof_size',
    'proof_mime',
    'payment_method_snapshot',
    'verified_by',
    'verified_at',
    'rejection_reason',
])]
class PaymentSubmission extends Model
{
    /** @use HasFactory<PaymentSubmissionFactory> */
    use BelongsToHouse, HasFactory;

    public const STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /**
     * Financial and identity fields that can never change after submission.
     */
    private const array IMMUTABLE_FIELDS = [
        'house_id',
        'subscription_order_id',
        'payment_method_id',
        'channel',
        'payment_gateway_id',
        'user_id',
        'currency',
        'amount',
        'sender_number',
        'transaction_id',
        'payment_date',
        'note',
        'proof_path',
        'proof_size',
        'proof_mime',
        'payment_method_snapshot',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING_VERIFICATION,
        'currency' => 'BDT',
        'channel' => 'manual',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'payment_date' => 'date:Y-m-d',
            'proof_size' => 'integer',
            'payment_method_snapshot' => 'array',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $submission): void {
            // Every new submission starts pending; approval happens only through
            // a separate verification action.
            $submission->status = PaymentStatus::PendingVerification;
            $submission->verified_by = null;
            $submission->verified_at = null;
            $submission->rejection_reason = null;
        });

        static::updating(function (self $submission): void {
            $currentStatus = $submission->getRawOriginal('status');
            $status = is_string($currentStatus)
                ? PaymentStatus::from($currentStatus)
                : $currentStatus;

            if ($status instanceof PaymentStatus && $status->isTerminal()) {
                throw new LogicException(
                    "Payment submissions with status {$status->value} cannot be modified.",
                );
            }

            if ($submission->isDirty(self::IMMUTABLE_FIELDS)) {
                throw new LogicException(
                    'Payment submission amounts, transaction details, and snapshots are immutable.',
                );
            }

            if (
                $submission->isDirty(['verified_by', 'verified_at', 'rejection_reason'])
                && ! $submission->isDirty('status')
            ) {
                throw new LogicException(
                    'Payment verification details can only be set with a status change.',
                );
            }

            if ($submission->isDirty('status')) {
                $target = $submission->status instanceof PaymentStatus
                    ? $submission->status
                    : PaymentStatus::from((string) $submission->status);

                if ($status instanceof PaymentStatus && ! $status->canTransitionTo($target)) {
                    throw new LogicException(
                        "Payment status cannot transition from {$status->value} to {$target->value}.",
                    );
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Payment submissions cannot be deleted.');
        });
    }

    public function hasProof(): bool
    {
        return $this->proof_path !== null;
    }

    /**
     * @return BelongsTo<SubscriptionOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /**
     * @return BelongsTo<PaymentMethod, $this>
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')
            ->withoutGlobalScope(UserHouseScope::class);
    }
}
