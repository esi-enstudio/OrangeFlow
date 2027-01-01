<?php

namespace App\Support\Gateways;

final readonly class GatewayWebhookResult
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public bool $signatureValid,
        public string $eventId,
        public string $eventType,
        public string $outcome,
        public ?string $reference = null,
        public ?string $status = null,
        public ?string $valId = null,
        public ?string $transactionId = null,
        public ?string $failureReason = null,
        public array $payload = [],
    ) {}

    public function isSuccess(): bool
    {
        return $this->outcome === 'success';
    }

    public function isCancelled(): bool
    {
        return $this->outcome === 'cancelled';
    }
}
