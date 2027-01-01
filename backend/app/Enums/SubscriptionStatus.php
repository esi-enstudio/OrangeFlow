<?php

namespace App\Enums;

enum SubscriptionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Suspended = 'suspended';
    case Trialing = 'trialing';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Active => 'Active',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
            self::Suspended => 'Suspended',
            self::Trialing => 'Trialing',
        };
    }

    public function grantsAccess(): bool
    {
        return in_array($this, [self::Active, self::Trialing], true);
    }

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [
                self::Active,
                self::Trialing,
                self::Cancelled,
                self::Expired,
            ], true),
            self::Trialing => in_array($target, [
                self::Active,
                self::Expired,
                self::Cancelled,
                self::Suspended,
            ], true),
            self::Active => in_array($target, [
                self::Expired,
                self::Cancelled,
                self::Suspended,
            ], true),
            self::Suspended => in_array($target, [
                self::Active,
                self::Expired,
                self::Cancelled,
            ], true),
            self::Expired, self::Cancelled => false,
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Expired, self::Cancelled], true);
    }
}
