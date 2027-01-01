<?php

namespace App\Enums;

enum SubscriptionOrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case PaymentSubmitted = 'payment_submitted';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PendingPayment => 'Payment awaiting',
            self::PaymentSubmitted => 'Payment submitted',
            self::Paid => 'Paid',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::PendingPayment => in_array($target, [
                self::PaymentSubmitted,
                self::Cancelled,
                self::Expired,
            ], true),
            self::PaymentSubmitted => in_array($target, [
                self::Paid,
                self::Cancelled,
            ], true),
            self::Paid, self::Cancelled, self::Expired => false,
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Paid,
            self::Cancelled,
            self::Expired,
        ], true);
    }
}
