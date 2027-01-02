<?php

namespace App\Enums;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly',
            self::Quarterly => 'Quarterly',
            self::Yearly => 'Yearly',
        };
    }

    public function defaultDurationDays(): int
    {
        return match ($this) {
            self::Monthly => 30,
            self::Quarterly => 90,
            self::Yearly => 365,
        };
    }

    public function sortOrder(): int
    {
        return match ($this) {
            self::Monthly => 0,
            self::Quarterly => 1,
            self::Yearly => 2,
        };
    }
}
