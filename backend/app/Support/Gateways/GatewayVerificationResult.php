<?php

namespace App\Support\Gateways;

final readonly class GatewayVerificationResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public bool $verified,
        public bool $successful,
        public ?string $status = null,
        public ?string $transactionId = null,
        public ?string $reference = null,
        public ?string $amount = null,
        public ?string $currency = null,
        public ?string $failureReason = null,
        public ?string $recurringToken = null,
        public array $raw = [],
    ) {}

    public static function unverified(string $reason): self
    {
        return new self(
            verified: false,
            successful: false,
            status: 'ERROR',
            failureReason: $reason,
        );
    }

    public static function declined(?string $status, ?string $reason = null): self
    {
        return new self(
            verified: true,
            successful: false,
            status: $status,
            failureReason: $reason ?? 'The payment was not completed.',
        );
    }
}
