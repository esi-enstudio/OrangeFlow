<?php

namespace App\Enums;

enum GatewayCheckoutStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Succeeded;
    }

    public function canTransitionTo(self $target): bool
    {
        if ($this === $target) {
            return true;
        }

        return match ($this) {
            self::Pending => in_array($target, [
                self::Succeeded,
                self::Failed,
                self::Cancelled,
            ], true),
            self::Failed, self::Cancelled => $target === self::Succeeded,
            self::Succeeded => false,
        };
    }
}
