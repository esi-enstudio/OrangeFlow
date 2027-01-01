<?php

namespace App\Contracts;

use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\PaymentGateway;
use App\Models\SubscriptionOrder;
use App\Support\Gateways\GatewayChargeResult;
use App\Support\Gateways\GatewayInitializationResult;
use App\Support\Gateways\GatewayVerificationResult;
use App\Support\Gateways\GatewayWebhookResult;
use Illuminate\Http\Request;

interface PaymentGatewayDriver
{
    /**
     * Human readable gateway driver name.
     */
    public function name(): string;

    /**
     * Credential keys the driver requires. Values are stored encrypted.
     *
     * @return array<int, string>
     */
    public function credentialKeys(): array;

    /**
     * Whether the driver can charge a saved recurring token without the payer.
     */
    public function supportsRecurring(): bool;

    /**
     * Initialize a hosted checkout and return the redirect URL.
     *
     * @param  array{urls: array{success: string, fail: string, cancel: string, webhook: string}, customer: array{name: string, email: string, phone: string, address: string, city: string, country: string}, product_name: string}  $context
     */
    public function initializeCheckout(
        PaymentGateway $gateway,
        GatewayCheckout $checkout,
        SubscriptionOrder $order,
        array $context,
    ): GatewayInitializationResult;

    /**
     * Server-to-server verification of a payment result.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyPayment(PaymentGateway $gateway, array $payload): GatewayVerificationResult;

    /**
     * Verify a webhook request signature and normalize the event.
     */
    public function verifyWebhook(PaymentGateway $gateway, Request $request): GatewayWebhookResult;

    /**
     * Charge a saved recurring token. Only called when supportsRecurring() is true.
     */
    public function chargeRecurring(
        PaymentGateway $gateway,
        GatewayPaymentToken $token,
        SubscriptionOrder $order,
        string $reference,
    ): GatewayChargeResult;
}
