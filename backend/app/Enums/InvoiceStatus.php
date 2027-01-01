<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case Issued = 'issued';

    public function label(): string
    {
        return 'Issued';
    }
}
