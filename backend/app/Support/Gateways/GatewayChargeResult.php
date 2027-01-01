<?php

namespace App\Support\Gateways;

final readonly class GatewayChargeResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public bool $successful,
        public ?string $transactionId = null,
        public ?string $amount = null,
        public ?string $currency = null,
        public ?string $reference = null,
        public ?string $failureReason = null,
        public ?string $recurringToken = null,
        public array $raw = [],
    ) {}

    public static function failed(string $reason, ?string $reference = null): self
    {
        return new self(
            successful: false,
            reference: $reference,
            failureReason: $reason,
        );
    }
}
