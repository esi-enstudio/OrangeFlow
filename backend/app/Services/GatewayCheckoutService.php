<?php

namespace App\Services;

use App\Enums\GatewayCheckoutStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\GatewayException;
use App\Models\GatewayCheckout;
use App\Models\House;
use App\Models\PaymentGateway;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class GatewayCheckoutService
{
    public function __construct(
        private readonly PaymentGatewayManager $manager,
        private readonly SubscriptionOrderService $orders,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Initialize a hosted gateway checkout for a pending order.
     *
     * @return array{checkout: GatewayCheckout, redirect_url: string}
     */
    public function initiate(
        SubscriptionOrder $order,
        PaymentGateway $gateway,
        User $actor,
        House $house,
    ): array {
        if ((string) $order->house_id !== (string) $house->getKey()) {
            throw GatewayException::orderNotPayable();
        }

        $driver = $this->manager->driver($gateway);

        if (! $gateway->is_active) {
            throw GatewayException::inactive();
        }

        if (! $gateway->hasRequiredCredentials()) {
            throw GatewayException::notConfigured();
        }

        $orderStatus = $order->status instanceof SubscriptionOrderStatus
            ? $order->status
            : SubscriptionOrderStatus::from((string) $order->status);

        if ($orderStatus === SubscriptionOrderStatus::PendingPayment && $order->isOverdue()) {
            $this->orders->transition($order, SubscriptionOrderStatus::Expired, null);

            throw GatewayException::orderNotPayable();
        }

        if ($orderStatus !== SubscriptionOrderStatus::PendingPayment) {
            throw GatewayException::orderNotPayable();
        }

        $attempts = (int) GatewayCheckout::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('house_id', $house->getKey())
            ->where('subscription_order_id', $order->getKey())
            ->count();

        $maxAttempts = max(1, (int) config('billing.gateways.max_attempts_per_order', 3));

        if ($attempts >= $maxAttempts) {
            throw GatewayException::maxAttempts();
        }

        $reference = $this->generateReference();
        $callbackUrl = rtrim((string) config('app.url'), '/')
            .'/api/payments/gateway/'.$gateway->slug.'/callback';
        $webhookUrl = $callbackUrl.'/webhook';

        $checkout = GatewayCheckout::create([
            'reference' => $reference,
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => $order->getKey(),
            'payment_gateway_id' => $gateway->getKey(),
            'user_id' => $actor->getKey(),
            'amount' => $order->total_amount,
            'currency' => $order->currency,
            'status' => GatewayCheckoutStatus::Pending,
            'attempt_number' => $attempts + 1,
            'request_payload' => [
                'order_number' => $order->order_number,
                'callback_url' => $callbackUrl,
            ],
            'initiated_at' => now(),
        ]);

        $planSnapshot = is_array($order->plan_snapshot) ? $order->plan_snapshot : [];
        $planName = is_string($planSnapshot['name'] ?? null) && $planSnapshot['name'] !== ''
            ? $planSnapshot['name']
            : 'Subscription';

        $context = [
            'urls' => [
                'success' => $callbackUrl,
                'fail' => $callbackUrl,
                'cancel' => $callbackUrl,
                'webhook' => $webhookUrl,
            ],
            'customer' => [
                'name' => (string) ($actor->name ?? 'House Admin'),
                'email' => (string) ($actor->email ?? 'billing@example.com'),
                'phone' => (string) ($house->phone ?? '01700000000'),
                'address' => (string) ($house->address ?? $house->name ?? 'Dhaka'),
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'product_name' => $planName.' subscription',
        ];

        try {
            $result = $driver->initializeCheckout($gateway, $checkout, $order, $context);
        } catch (Throwable $exception) {
            $checkout->status = GatewayCheckoutStatus::Failed;
            $checkout->failure_reason = Str::limit(
                $exception instanceof GatewayException
                    ? $exception->getMessage()
                    : 'Unable to initialize the gateway checkout.',
                500,
                '',
            );
            $checkout->failed_at = now();
            $checkout->save();

            $this->auditLog->record(
                'gateway_checkout.failed',
                $checkout,
                ['status' => GatewayCheckoutStatus::Pending->value],
                [
                    'status' => GatewayCheckoutStatus::Failed->value,
                    'reference' => $checkout->reference,
                    'house_id' => (string) $checkout->house_id,
                    'subscription_order_id' => $checkout->subscription_order_id,
                    'order_number' => $order->order_number,
                    'payment_gateway_id' => $checkout->payment_gateway_id,
                    'amount' => $checkout->amount,
                    'currency' => $checkout->currency,
                    'failure_reason' => $checkout->failure_reason,
                ],
                $actor,
            );

            throw $exception instanceof GatewayException
                ? $exception
                : GatewayException::initializationFailed();
        }

        $checkout->gateway_session_id = $result->sessionId !== null
            ? Str::limit($result->sessionId, 100, '')
            : null;
        $checkout->response_payload = $result->payload;
        $checkout->save();

        $this->auditLog->record(
            'gateway_checkout.initiated',
            $checkout,
            [],
            [
                'status' => $checkout->statusEnum()->value,
                'reference' => $checkout->reference,
                'house_id' => (string) $checkout->house_id,
                'subscription_order_id' => $checkout->subscription_order_id,
                'order_number' => $order->order_number,
                'payment_gateway_id' => $checkout->payment_gateway_id,
                'attempt_number' => $checkout->attempt_number,
                'amount' => $checkout->amount,
                'currency' => $checkout->currency,
            ],
            $actor,
        );

        return [
            'checkout' => $checkout->refresh(),
            'redirect_url' => $result->redirectUrl,
        ];
    }

    private function generateReference(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $reference = 'GWC-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));

            $exists = GatewayCheckout::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('reference', $reference)
                ->exists();

            if (! $exists) {
                return $reference;
            }
        }

        throw GatewayException::initializationFailed();
    }
}
