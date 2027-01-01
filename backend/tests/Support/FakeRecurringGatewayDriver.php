<?php

namespace Tests\Support;

use App\Contracts\PaymentGatewayDriver;
use App\Enums\GatewayMode;
use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\PaymentGateway;
use App\Models\SubscriptionOrder;
use App\Support\Gateways\GatewayChargeResult;
use App\Support\Gateways\GatewayInitializationResult;
use App\Support\Gateways\GatewayVerificationResult;
use App\Support\Gateways\GatewayWebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Test-only gateway driver that supports saved-token recurring charges.
 */
class FakeRecurringGatewayDriver implements PaymentGatewayDriver
{
    public static bool $verified = true;

    public static bool $successful = true;

    public static ?string $failureReason = null;

    public static ?string $recurringToken = null;

    public static ?string $transactionId = null;

    public static ?string $chargeFailure = null;

    public static ?string $chargeTransactionId = null;

    public static function reset(): void
    {
        self::$verified = true;
        self::$successful = true;
        self::$failureReason = null;
        self::$recurringToken = null;
        self::$transactionId = null;
        self::$chargeFailure = null;
        self::$chargeTransactionId = null;
    }

    public function name(): string
    {
        return 'Fake Recurring Gateway';
    }

    /**
     * @return array<int, string>
     */
    public function credentialKeys(): array
    {
        return ['api_key'];
    }

    public function supportsRecurring(): bool
    {
        return true;
    }

    public function initializeCheckout(
        PaymentGateway $gateway,
        GatewayCheckout $checkout,
        SubscriptionOrder $order,
        array $context,
    ): GatewayInitializationResult {
        return new GatewayInitializationResult(
            redirectUrl: 'https://fake-gateway.test/checkout/'.$checkout->reference,
            sessionId: 'fake_'.$checkout->reference,
            payload: ['status' => 'SUCCESS'],
        );
    }

    public function verifyPayment(PaymentGateway $gateway, array $payload): GatewayVerificationResult
    {
        if (! self::$verified) {
            return GatewayVerificationResult::unverified(self::$failureReason ?? 'Verification unavailable.');
        }

        if (! self::$successful) {
            return new GatewayVerificationResult(
                verified: true,
                successful: false,
                status: 'FAILED',
                reference: is_string($payload['tran_id'] ?? null) ? $payload['tran_id'] : null,
                failureReason: self::$failureReason ?? 'The payment was declined by the gateway.',
            );
        }

        return new GatewayVerificationResult(
            verified: true,
            successful: true,
            status: 'VALID',
            transactionId: self::$transactionId ?? (is_string($payload['bank_tran_id'] ?? null)
                ? $payload['bank_tran_id']
                : 'FAKE-'.Str::upper(Str::random(10))),
            reference: is_string($payload['tran_id'] ?? null) ? $payload['tran_id'] : null,
            amount: isset($payload['amount']) && is_scalar($payload['amount']) ? (string) $payload['amount'] : null,
            currency: isset($payload['currency']) && is_scalar($payload['currency']) ? (string) $payload['currency'] : null,
            recurringToken: self::$recurringToken,
            raw: ['status' => 'VALID'],
        );
    }

    public function verifyWebhook(PaymentGateway $gateway, Request $request): GatewayWebhookResult
    {
        $payload = $request->isMethod('post') ? $request->post() : $request->query();
        $payload = is_array($payload) ? $payload : [];

        $secret = $gateway->credential('api_key') ?? '';
        $provided = (string) $request->header('X-Fake-Signature', '');
        $expected = hash_hmac('sha256', (string) $request->getContent(), $secret);

        $status = strtolower(trim((string) ($payload['status'] ?? 'success')));
        $outcome = match ($status) {
            'success' => 'success',
            'cancelled', 'canceled' => 'cancelled',
            default => 'failure',
        };

        return new GatewayWebhookResult(
            signatureValid: $provided !== '' && hash_equals($expected, $provided),
            eventId: (string) ($payload['event_id'] ?? hash('sha256', (string) json_encode($payload))),
            eventType: 'payment.'.$outcome,
            outcome: $outcome,
            reference: is_string($payload['tran_id'] ?? null) ? $payload['tran_id'] : null,
            status: strtoupper($status),
            valId: is_string($payload['val_id'] ?? null) ? $payload['val_id'] : null,
            transactionId: is_string($payload['bank_tran_id'] ?? null) ? $payload['bank_tran_id'] : null,
            failureReason: $outcome === 'success' ? null : (string) ($payload['reason'] ?? 'The payment failed.'),
            payload: $payload,
        );
    }

    public function chargeRecurring(
        PaymentGateway $gateway,
        GatewayPaymentToken $token,
        SubscriptionOrder $order,
        string $reference,
    ): GatewayChargeResult {
        if (self::$chargeFailure !== null) {
            return GatewayChargeResult::failed(self::$chargeFailure, $reference);
        }

        return new GatewayChargeResult(
            successful: true,
            transactionId: self::$chargeTransactionId ?? 'FAKE-REC-'.Str::upper(Str::random(10)),
            amount: (string) $order->total_amount,
            currency: (string) $order->currency,
            reference: $reference,
            raw: ['status' => 'success'],
        );
    }
}
