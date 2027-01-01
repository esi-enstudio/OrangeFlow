<?php

namespace App\Enums;

enum GatewayMode: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    public function label(): string
    {
        return match ($this) {
            self::Sandbox => 'Sandbox',
            self::Production => 'Production',
        };
    }

    public function isProduction(): bool
    {
        return $this === self::Production;
    }
}
