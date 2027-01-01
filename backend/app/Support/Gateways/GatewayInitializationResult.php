<?php

namespace App\Support\Gateways;

final readonly class GatewayInitializationResult
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $redirectUrl,
        public ?string $sessionId = null,
        public array $payload = [],
    ) {}
}
