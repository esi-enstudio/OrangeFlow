<?php

namespace App\Services\Gateways;

use App\Contracts\PaymentGatewayDriver;
use App\Enums\GatewayMode;
use App\Exceptions\GatewayException;
use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\PaymentGateway;
use App\Models\SubscriptionOrder;
use App\Support\Gateways\GatewayChargeResult;
use App\Support\Gateways\GatewayInitializationResult;
use App\Support\Gateways\GatewayVerificationResult;
use App\Support\Gateways\GatewayWebhookResult;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

class SslCommerzGatewayDriver implements PaymentGatewayDriver
{
    private const SANDBOX_BASE = 'https://sandbox.sslcommerz.com';

    private const PRODUCTION_BASE = 'https://securepay.sslcommerz.com';

    public function name(): string
    {
        return 'SSLCommerz';
    }

    /**
     * @return array<int, string>
     */
    public function credentialKeys(): array
    {
        return ['store_id', 'store_password'];
    }

    public function supportsRecurring(): bool
    {
        return false;
    }

    public function initializeCheckout(
        PaymentGateway $gateway,
        GatewayCheckout $checkout,
        SubscriptionOrder $order,
        array $context,
    ): GatewayInitializationResult {
        $storeId = $gateway->credential('store_id');
        $storePassword = $gateway->credential('store_password');

        if ($storeId === null || $storePassword === null) {
            throw GatewayException::notConfigured();
        }

        $customer = $context['customer'] ?? [];
        $urls = $context['urls'] ?? [];

        $payload = [
            'store_id' => $storeId,
            'store_passwd' => $storePassword,
            'total_amount' => Money::normalize((string) $checkout->amount),
            'currency' => (string) $checkout->currency,
            'tran_id' => (string) $checkout->reference,
            'success_url' => (string) ($urls['success'] ?? ''),
            'fail_url' => (string) ($urls['fail'] ?? ''),
            'cancel_url' => (string) ($urls['cancel'] ?? ''),
            'ipn_url' => (string) ($urls['webhook'] ?? ''),
            'cus_name' => (string) ($customer['name'] ?? 'House Admin'),
            'cus_email' => (string) ($customer['email'] ?? 'billing@example.com'),
            'cus_phone' => (string) ($customer['phone'] ?? '01700000000'),
            'cus_add1' => (string) ($customer['address'] ?? 'Dhaka'),
            'cus_city' => (string) ($customer['city'] ?? 'Dhaka'),
            'cus_country' => (string) ($customer['country'] ?? 'Bangladesh'),
            'shipping_method' => 'NO',
            'num_of_item' => 1,
            'product_name' => (string) ($context['product_name'] ?? 'Subscription'),
            'product_category' => 'Subscription',
            'product_profile' => 'general',
            'value_a' => (string) $checkout->reference,
        ];

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(20)
                ->post($this->baseUrl($gateway).'/gwprocess/v4/api.php', $payload);
        } catch (ConnectionException|Throwable) {
            throw GatewayException::initializationFailed();
        }

        if (! $response->successful()) {
            throw GatewayException::initializationFailed();
        }

        $data = $response->json();

        if (
            ! is_array($data)
            || strtoupper((string) ($data['status'] ?? '')) !== 'SUCCESS'
            || ! is_string($data['GatewayPageURL'] ?? null)
            || trim($data['GatewayPageURL']) === ''
        ) {
            throw GatewayException::initializationFailed();
        }

        return new GatewayInitializationResult(
            redirectUrl: (string) $data['GatewayPageURL'],
            sessionId: is_string($data['sessionkey'] ?? null) ? $data['sessionkey'] : null,
            payload: ['status' => 'SUCCESS'],
        );
    }

    public function verifyPayment(PaymentGateway $gateway, array $payload): GatewayVerificationResult
    {
        $valId = trim((string) ($payload['val_id'] ?? ''));
        $storeId = $gateway->credential('store_id');
        $storePassword = $gateway->credential('store_password');

        if ($storeId === null || $storePassword === null) {
            return GatewayVerificationResult::unverified('This payment gateway is not configured.');
        }

        if ($valId === '') {
            return GatewayVerificationResult::unverified('Missing gateway validation ID.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->get($this->baseUrl($gateway).'/validator/api/validationserverAPI.php', [
                    'val_id' => $valId,
                    'store_id' => $storeId,
                    'store_passwd' => $storePassword,
                    'v' => 1,
                    'format' => 'json',
                ]);
        } catch (ConnectionException|Throwable) {
            return GatewayVerificationResult::unverified('Unable to verify the payment with the gateway.');
        }

        if (! $response->successful()) {
            return GatewayVerificationResult::unverified('Unable to verify the payment with the gateway.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            return GatewayVerificationResult::unverified('Unexpected gateway verification response.');
        }

        $status = strtoupper((string) ($data['status'] ?? ''));
        $raw = $this->safeValidationFields($data);
        $amount = isset($data['amount']) ? Money::normalize((string) $data['amount']) : null;
        $currency = isset($data['currency']) && is_string($data['currency'])
            ? strtoupper($data['currency'])
            : null;
        $transactionId = $this->firstNonEmpty($data, ['bank_tran_id', 'val_id']);
        $reference = isset($data['tran_id']) && is_string($data['tran_id']) ? $data['tran_id'] : null;

        if (in_array($status, ['VALID', 'VALIDATED'], true)) {
            if ($transactionId === null) {
                return GatewayVerificationResult::unverified('The gateway did not return a transaction ID.');
            }

            return new GatewayVerificationResult(
                verified: true,
                successful: true,
                status: $status,
                transactionId: $transactionId,
                reference: $reference,
                amount: $amount,
                currency: $currency,
                raw: $raw,
            );
        }

        return new GatewayVerificationResult(
            verified: true,
            successful: false,
            status: $status !== '' ? $status : 'INVALID',
            transactionId: $transactionId,
            reference: $reference,
            amount: $amount,
            currency: $currency,
            failureReason: 'The gateway reported payment status '.($status !== '' ? $status : 'INVALID').'.',
            raw: $raw,
        );
    }

    public function verifyWebhook(PaymentGateway $gateway, Request $request): GatewayWebhookResult
    {
        $payload = $request->isMethod('post') ? $request->post() : $request->query();
        $payload = is_array($payload) ? $payload : [];

        $status = strtoupper(trim((string) ($payload['status'] ?? '')));
        $reference = trim((string) ($payload['tran_id'] ?? ''));
        $valId = isset($payload['val_id']) && is_string($payload['val_id']) ? trim($payload['val_id']) : null;
        $transactionId = isset($payload['bank_tran_id']) && is_string($payload['bank_tran_id'])
            ? trim($payload['bank_tran_id'])
            : null;

        $outcome = match ($status) {
            'VALID', 'VALIDATED' => 'success',
            'CANCELLED' => 'cancelled',
            default => 'failure',
        };

        $eventId = hash('sha256', implode('|', [
            $status,
            $reference,
            $valId ?? '',
            $transactionId ?? '',
        ]));

        $eventType = match ($outcome) {
            'success' => 'payment.success',
            'cancelled' => 'payment.cancelled',
            default => 'payment.failed',
        };

        $failureReason = $outcome === 'success'
            ? null
            : 'The gateway reported payment status '.($status !== '' ? $status : 'FAILED').'.';

        return new GatewayWebhookResult(
            signatureValid: $this->signatureValid($gateway, $payload),
            eventId: $eventId,
            eventType: $eventType,
            outcome: $outcome,
            reference: $reference !== '' ? $reference : null,
            status: $status !== '' ? $status : null,
            valId: $valId !== null && $valId !== '' ? $valId : null,
            transactionId: $transactionId !== null && $transactionId !== '' ? $transactionId : null,
            failureReason: $failureReason,
            payload: $this->safeWebhookFields($payload),
        );
    }

    public function chargeRecurring(
        PaymentGateway $gateway,
        GatewayPaymentToken $token,
        SubscriptionOrder $order,
        string $reference,
    ): GatewayChargeResult {
        throw GatewayException::notRecurring();
    }

    private function signatureValid(PaymentGateway $gateway, array $payload): bool
    {
        $storePassword = $gateway->credential('store_password');

        if ($storePassword === null) {
            return false;
        }

        $verifyKey = $payload['verify_key'] ?? null;
        $verifySign = $payload['verify_sign'] ?? null;
        $verifySignSha2 = $payload['verify_sign_sha2'] ?? null;

        if (! is_string($verifyKey) || trim($verifyKey) === '' || ! is_string($verifySign) || $verifySign === '') {
            return false;
        }

        $fields = explode(',', $verifyKey);
        $data = [];

        foreach ($fields as $field) {
            $field = trim($field);

            if ($field === '' || in_array($field, ['verify_sign', 'verify_key', 'verify_sign_sha2'], true)) {
                continue;
            }

            if (array_key_exists($field, $payload) && is_scalar($payload[$field])) {
                $data[$field] = (string) $payload[$field];
            }
        }

        $data['store_passwd'] = md5($storePassword);
        ksort($data);

        $parts = [];
        foreach ($data as $key => $value) {
            $parts[] = $key.'='.$value;
        }

        $hashString = implode('&', $parts);

        if (hash_equals(md5($hashString), strtolower($verifySign))) {
            return true;
        }

        return is_string($verifySignSha2)
            && $verifySignSha2 !== ''
            && hash_equals(hash('sha256', $hashString), strtolower($verifySignSha2));
    }

    private function baseUrl(PaymentGateway $gateway): string
    {
        return $gateway->modeEnum() === GatewayMode::Production
            ? self::PRODUCTION_BASE
            : self::SANDBOX_BASE;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function safeValidationFields(array $data): array
    {
        return $this->safeFields($data, [
            'status',
            'tran_id',
            'val_id',
            'bank_tran_id',
            'amount',
            'currency',
            'currency_type',
            'card_type',
            'risk_level',
            'risk_title',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function safeWebhookFields(array $data): array
    {
        return $this->safeFields($data, [
            'status',
            'tran_id',
            'val_id',
            'bank_tran_id',
            'amount',
            'currency',
            'store_amount',
            'card_type',
            'risk_level',
            'risk_title',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    private function safeFields(array $data, array $keys): array
    {
        $safe = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && is_scalar($data[$key])) {
                $safe[$key] = $data[$key];
            }
        }

        return $safe;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     */
    private function firstNonEmpty(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = trim((string) $data[$key]);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }
}
