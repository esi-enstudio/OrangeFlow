<?php

namespace App\Enums;

enum PaymentMethodType: string
{
    case Bkash = 'bkash';
    case Nagad = 'nagad';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Bkash => 'bKash',
            self::Nagad => 'Nagad',
            self::BankTransfer => 'Bank Transfer',
            self::Other => 'Other Manual Method',
        };
    }

    public function requiresSenderNumber(): bool
    {
        return in_array($this, [self::Bkash, self::Nagad], true);
    }
}
