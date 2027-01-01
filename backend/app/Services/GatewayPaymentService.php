<?php

namespace App\Services;

use App\Enums\GatewayCheckoutStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\GatewayException;
use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\GatewayWebhookEvent;
use App\Models\House;
use App\Models\PaymentGateway;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Support\Gateways\GatewayChargeResult;
use App\Support\Gateways\GatewayVerificationResult;
use App\Support\Money;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class GatewayPaymentService
{
    public function __construct(
        private readonly PaymentGatewayManager $manager,
        private readonly HouseContextRunner $context,
        private readonly SubscriptionOrderService $orders,
        private readonly PaymentApprovalService $approvals,
        private readonly SubscriptionGraceService $grace,
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Handle a payer-facing gateway callback. The payload is never trusted for
     * approval: every result is verified server-to-server with the driver.
     */
    public function callback(PaymentGateway $gateway, Request $request): string
    {
        $payload = $request->isMethod('post') ? $request->post() : $request->query();
        $payload = is_array($payload) ? $payload : [];
        $reference = trim((string) ($payload['tran_id'] ?? ''));

        $checkout = $this->findCheckout($gateway, $reference);

        if ($checkout === null) {
            return $this->frontendRedirect('error', null, 'unknown_reference');
        }

        if ($checkout->isSucceeded()) {
            return $this->frontendRedirect('success', $checkout);
        }

        $driver = $this->manager->driver($gateway);
        $verification = $driver->verifyPayment($gateway, $payload);

        if (! $verification->verified) {
            return $this->frontendRedirect('pending', $checkout, 'verification_unavailable');
        }

        if (! $verification->successful) {
            $status = strtoupper((string) ($verification->status ?? ''));
            $this->markFailed(
                $checkout,
                $verification->failureReason ?? 'The payment was not completed.',
                $status === 'CANCELLED' ? 'cancelled' : 'failed',
            );

            return $this->frontendRedirect($status === 'CANCELLED' ? 'cancelled' : 'failed', $checkout);
        }

        if ($verification->reference !== null && $verification->reference !== $checkout->reference) {
            $this->markFailed($checkout, 'Gateway transaction reference mismatch.', 'failed');

            return $this->frontendRedirect('failed', $checkout, 'reference_mismatch');
        }

        $mismatch = $this->mismatchReason($checkout, $verification->amount, $verification->currency);

        if ($mismatch !== null) {
            $this->markFailed($checkout, $mismatch, 'failed');

            return $this->frontendRedirect('failed', $checkout, 'amount_mismatch');
        }

        if ($verification->transactionId === null || trim($verification->transactionId) === '') {
            $this->markFailed($checkout, 'The gateway did not return a transaction ID.', 'failed');

            return $this->frontendRedirect('failed', $checkout);
        }

        try {
            $result = $this->completeVerifiedPayment(
                $gateway,
                $checkout,
                $verification->transactionId,
                $verification->amount,
                $verification->currency,
                $verification->raw,
                'gateway_callback',
                $verification->recurringToken,
            );
        } catch (GatewayException $exception) {
            $this->markFailed($checkout, $exception->getMessage(), 'failed');

            return $this->frontendRedirect('failed', $checkout->refresh(), 'payment_not_applied');
        }

        return $this->frontendRedirect('success', $checkout->refresh(), null, $result['order_number']);
    }

    /**
     * Handle a signed gateway webhook. Duplicate events are ignored and every
     * successful event is verified server-to-server before approval.
     */
    public function webhook(PaymentGateway $gateway, Request $request): JsonResponse
    {
        $driver = $this->manager->driver($gateway);
        $result = $driver->verifyWebhook($gateway, $request);

        if (! $result->signatureValid) {
            return response()->json(['message' => 'Invalid webhook signature.'], 403);
        }

        $payloadHash = hash('sha256', (string) json_encode($result->payload));

        try {
            $event = GatewayWebhookEvent::create([
                'payment_gateway_id' => $gateway->getKey(),
                'event_id' => $result->eventId,
                'event_type' => $result->eventType,
                'payload_hash' => $payloadHash,
                'status' => 'received',
                'payload' => $result->payload,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $event = GatewayWebhookEvent::query()
                ->where('payment_gateway_id', $gateway->getKey())
                ->where('event_id', $result->eventId)
                ->first();

            if ($event === null || in_array($event->status, ['processed', 'ignored'], true)) {
                return response()->json(['status' => 'ignored', 'reason' => 'duplicate']);
            }

            $event->status = 'received';
            $event->error = null;
            $event->processed_at = null;
            $event->save();
        }

        $checkout = $result->reference !== null
            ? $this->findCheckout($gateway, $result->reference)
            : null;

        if ($checkout === null) {
            $this->finishEvent($event, 'ignored', 'Unknown transaction reference.');

            return response()->json(['status' => 'ignored', 'reason' => 'unknown_reference']);
        }

        if ($checkout->isSucceeded()) {
            $this->finishEvent($event, 'processed');

            return response()->json(['status' => 'ok']);
        }

        if (! $result->isSuccess()) {
            $this->markFailed(
                $checkout,
                $result->failureReason ?? 'The payment was not completed.',
                $result->isCancelled() ? 'cancelled' : 'failed',
            );

            $this->finishEvent($event, 'processed');

            return response()->json(['status' => 'ok']);
        }

        $verification = $driver->verifyPayment($gateway, array_merge($result->payload, [
            'val_id' => $result->valId ?? '',
            'tran_id' => $result->reference,
        ]));

        if (! $verification->verified) {
            $this->finishEvent($event, 'deferred', $verification->failureReason ?? 'Verification unavailable.');

            return response()->json(['status' => 'deferred'], 503);
        }

        if (! $verification->successful) {
            $this->markFailed(
                $checkout,
                $verification->failureReason ?? 'The payment was not completed.',
                'failed',
            );

            $this->finishEvent($event, 'failed', $verification->failureReason);

            return response()->json(['status' => 'failed']);
        }

        if ($verification->reference !== null && $verification->reference !== $checkout->reference) {
            $this->markFailed($checkout, 'Gateway transaction reference mismatch.', 'failed');
            $this->finishEvent($event, 'failed', 'Gateway transaction reference mismatch.');

            return response()->json(['status' => 'failed']);
        }

        $mismatch = $this->mismatchReason($checkout, $verification->amount, $verification->currency);

        if ($mismatch !== null) {
            $this->markFailed($checkout, $mismatch, 'failed');
            $this->finishEvent($event, 'failed', $mismatch);

            return response()->json(['status' => 'failed']);
        }

        if ($verification->transactionId === null || trim($verification->transactionId) === '') {
            $this->markFailed($checkout, 'The gateway did not return a transaction ID.', 'failed');
            $this->finishEvent($event, 'failed', 'Missing transaction ID.');

            return response()->json(['status' => 'failed']);
        }

        try {
            $this->completeVerifiedPayment(
                $gateway,
                $checkout,
                $verification->transactionId,
                $verification->amount,
                $verification->currency,
                $verification->raw,
                'gateway_webhook',
                $verification->recurringToken,
            );
        } catch (GatewayException $exception) {
            $this->markFailed($checkout, $exception->getMessage(), 'failed');
            $this->finishEvent($event, 'failed', $exception->getMessage());

            return response()->json(['status' => 'failed']);
        } catch (Throwable $exception) {
            report($exception);
            $this->finishEvent($event, 'failed', Str::limit($exception->getMessage(), 500, ''));

            return response()->json(['status' => 'error'], 500);
        }

        $this->finishEvent($event, 'processed');

        return response()->json(['status' => 'ok']);
    }

    /**
     * Apply a successful server-side recurring charge (auto-renewal).
     *
     * @return array{payment: PaymentSubmission, order_number: string, house: House, already: bool}
     */
    public function applyCharge(
        GatewayCheckout $checkout,
        GatewayChargeResult $result,
        ?User $actor = null,
    ): array {
        $gateway = PaymentGateway::query()->findOrFail($checkout->payment_gateway_id);

        if (! $result->successful) {
            throw new GatewayException($result->failureReason ?? 'The recurring payment failed.');
        }

        $mismatch = $this->mismatchReason($checkout, $result->amount, $result->currency);

        if ($mismatch !== null) {
            $this->markFailed($checkout, $mismatch, 'failed', $actor);

            throw new GatewayException($mismatch);
        }

        if ($result->transactionId === null || trim($result->transactionId) === '') {
            $this->markFailed($checkout, 'The gateway did not return a transaction ID.', 'failed', $actor);

            throw new GatewayException('The gateway did not return a transaction ID.');
        }

        return $this->completeVerifiedPayment(
            $gateway,
            $checkout,
            $result->transactionId,
            $result->amount,
            $result->currency,
            $result->raw,
            'auto_renewal',
            $result->recurringToken,
            $actor,
        );
    }

    /**
     * Mark a pending checkout as failed/cancelled, send the failure
     * notification, and apply the grace policy for failed renewal payments.
     * Subscription dates are never extended by a failed payment.
     */
    public function markFailed(
        GatewayCheckout $checkout,
        string $reason,
        string $status = 'failed',
        ?User $actor = null,
    ): GatewayCheckout {
        $target = $status === 'cancelled'
            ? GatewayCheckoutStatus::Cancelled
            : GatewayCheckoutStatus::Failed;

        $house = House::query()->find($checkout->house_id);

        if ($house === null) {
            return $checkout;
        }

        $this->context->run($house, function () use ($checkout, $reason, $target, $actor, $house): void {
            DB::transaction(function () use ($checkout, $reason, $target, $actor, $house): void {
                $locked = GatewayCheckout::query()
                    ->whereKey($checkout->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $locked->isPending()) {
                    return;
                }

                $previousStatus = $locked->statusEnum()->value;
                $locked->status = $target;
                $locked->failure_reason = Str::limit($reason, 500, '');
                $locked->failed_at = now();
                $locked->save();

                $order = SubscriptionOrder::query()
                    ->whereKey($locked->subscription_order_id)
                    ->first();

                $this->auditLog->record(
                    'gateway_checkout.failed',
                    $locked,
                    ['status' => $previousStatus],
                    [
                        'status' => $target->value,
                        'reference' => $locked->reference,
                        'house_id' => (string) $locked->house_id,
                        'subscription_order_id' => $locked->subscription_order_id,
                        'order_number' => $order?->order_number,
                        'payment_gateway_id' => $locked->payment_gateway_id,
                        'attempt_number' => $locked->attempt_number,
                        'amount' => $locked->amount,
                        'currency' => $locked->currency,
                        'failure_reason' => $locked->failure_reason,
                    ],
                    $actor,
                );

                $orderNumber = $order?->order_number ?? (string) $locked->subscription_order_id;

                $this->notifications->notifyHouseMembers(
                    $house,
                    'payment.failed',
                    'Payment failed',
                    "Payment for order {$orderNumber} failed: {$locked->failure_reason}",
                    [
                        'entity_type' => 'gateway_checkout',
                        'entity_id' => $locked->getKey(),
                        'checkout_id' => $locked->getKey(),
                        'order_id' => $locked->subscription_order_id,
                        'order_number' => $order?->order_number,
                        'payment_gateway_id' => $locked->payment_gateway_id,
                        'failure_reason' => $locked->failure_reason,
                        'action_url' => rtrim((string) config('app.url'), '/').'/billing/payments',
                    ],
                    'payment.failed:'.$locked->getKey(),
                );

                if ($order !== null && $order->isRenewal()) {
                    $this->grace->applyForOrder(
                        $order,
                        'Automatic payment failed: '.$locked->failure_reason,
                        $actor,
                    );
                }
            });
        });

        return $checkout->refresh();
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{payment: PaymentSubmission, order_number: string, house: House, already: bool}
     */
    private function completeVerifiedPayment(
        PaymentGateway $gateway,
        GatewayCheckout $checkout,
        string $transactionId,
        ?string $amount,
        ?string $currency,
        array $raw,
        string $source,
        ?string $recurringToken = null,
        ?User $actorOverride = null,
    ): array {
        $transactionId = Str::limit(trim($transactionId), 120, '');
        $house = House::query()->findOrFail($checkout->house_id);

        /** @var array{payment: PaymentSubmission, order_number: string, house: House, already: bool} $result */
        $result = $this->context->run($house, function () use (
            $gateway,
            $checkout,
            $transactionId,
            $raw,
            $source,
            $recurringToken,
            $actorOverride,
            $house,
        ): array {
            return DB::transaction(function () use (
                $gateway,
                $checkout,
                $transactionId,
                $raw,
                $source,
                $recurringToken,
                $actorOverride,
                $house,
            ): array {
                $locked = GatewayCheckout::query()
                    ->whereKey($checkout->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->isSucceeded()) {
                    $existingPayment = $locked->payment_submission_id !== null
                        ? PaymentSubmission::query()->find($locked->payment_submission_id)
                        : null;
                    $existingOrder = SubscriptionOrder::query()->find($locked->subscription_order_id);

                    if ($existingPayment !== null && $existingOrder !== null) {
                        return [
                            'payment' => $existingPayment,
                            'order_number' => $existingOrder->order_number,
                            'house' => $house,
                            'already' => true,
                        ];
                    }

                    throw GatewayException::orderNotPayable();
                }

                $order = SubscriptionOrder::query()
                    ->whereKey($locked->subscription_order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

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

                $duplicate = PaymentSubmission::query()
                    ->withoutGlobalScope(HouseScope::class)
                    ->where('transaction_id', $transactionId)
                    ->exists();

                if ($duplicate) {
                    throw new GatewayException('This gateway transaction has already been processed.');
                }

                $actor = $actorOverride ?? ($locked->user_id !== null ? User::query()->find($locked->user_id) : null);

                $submittedOrder = $this->orders->markPaymentSubmitted($order, $actor);

                $payment = PaymentSubmission::create([
                    'house_id' => (string) $submittedOrder->house_id,
                    'subscription_order_id' => $submittedOrder->getKey(),
                    'payment_method_id' => null,
                    'channel' => 'gateway',
                    'payment_gateway_id' => $gateway->getKey(),
                    'user_id' => $locked->user_id,
                    'status' => PaymentStatus::PendingVerification,
                    'currency' => $locked->currency,
                    'amount' => $locked->amount,
                    'sender_number' => null,
                    'transaction_id' => $transactionId,
                    'payment_date' => now()->toDateString(),
                    'note' => 'Paid via '.$gateway->name,
                    'payment_method_snapshot' => $this->gatewaySnapshot($gateway, $locked->reference),
                ]);

                $approved = $this->approvals->approve($payment, $actor, 'gateway');

                $previousStatus = $locked->statusEnum()->value;
                $locked->status = GatewayCheckoutStatus::Succeeded;
                $locked->gateway_transaction_id = $transactionId;
                $locked->verified_at = now();
                $locked->payment_submission_id = $payment->getKey();
                $locked->failure_reason = null;
                $locked->response_payload = $raw;
                $locked->save();

                if ($recurringToken !== null && trim($recurringToken) !== '') {
                    $this->storeRecurringToken($gateway, $locked, $submittedOrder, $recurringToken, $actor);
                }

                $this->auditLog->record(
                    'gateway_checkout.succeeded',
                    $locked,
                    ['status' => $previousStatus],
                    [
                        'status' => GatewayCheckoutStatus::Succeeded->value,
                        'reference' => $locked->reference,
                        'house_id' => (string) $locked->house_id,
                        'subscription_order_id' => $locked->subscription_order_id,
                        'order_number' => $submittedOrder->order_number,
                        'payment_gateway_id' => $gateway->getKey(),
                        'payment_submission_id' => $payment->getKey(),
                        'transaction_id' => $transactionId,
                        'amount' => $locked->amount,
                        'currency' => $locked->currency,
                        'verification_source' => $source,
                        'verified_at' => $locked->verified_at?->toIso8601String(),
                    ],
                    $actor,
                );

                return [
                    'payment' => $approved['payment'],
                    'order_number' => $approved['order_number'],
                    'house' => $house,
                    'already' => false,
                ];
            });
        });

        if (! $result['already']) {
            $this->approvals->finalize($house, $result['payment'], $result['order_number']);
        }

        return $result;
    }

    private function storeRecurringToken(
        PaymentGateway $gateway,
        GatewayCheckout $checkout,
        SubscriptionOrder $order,
        string $token,
        ?User $actor,
    ): void {
        $driver = $this->manager->driver($gateway);

        if (! $driver->supportsRecurring()) {
            return;
        }

        $subscriptionId = SubscriptionRenewal::query()
            ->where('subscription_order_id', $order->getKey())
            ->value('subscription_id')
            ?? Subscription::query()
                ->where('subscription_order_id', $order->getKey())
                ->value('id');

        $fingerprint = GatewayPaymentToken::fingerprintFor((string) $gateway->slug, $token);

        GatewayPaymentToken::query()->updateOrCreate(
            ['fingerprint' => $fingerprint],
            [
                'house_id' => (string) $checkout->house_id,
                'payment_gateway_id' => $gateway->getKey(),
                'subscription_id' => $subscriptionId,
                'token' => $token,
                'label' => Str::limit($gateway->name.' saved token', 100, ''),
                'is_active' => true,
                'created_by' => $actor?->getKey(),
            ],
        );
    }

    private function findCheckout(PaymentGateway $gateway, string $reference): ?GatewayCheckout
    {
        if (trim($reference) === '') {
            return null;
        }

        return GatewayCheckout::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('payment_gateway_id', $gateway->getKey())
            ->where('reference', $reference)
            ->first();
    }

    private function mismatchReason(GatewayCheckout $checkout, ?string $amount, ?string $currency): ?string
    {
        if ($amount !== null) {
            try {
                $normalized = Money::normalize($amount);
            } catch (Throwable) {
                return 'Payment amount does not match the order total.';
            }

            if (Money::compare($normalized, (string) $checkout->amount) !== 0) {
                return 'Payment amount does not match the order total.';
            }
        }

        if ($currency !== null && strtoupper(trim($currency)) !== strtoupper((string) $checkout->currency)) {
            return 'Payment currency does not match the order currency.';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewaySnapshot(PaymentGateway $gateway, string $reference): array
    {
        return [
            'id' => null,
            'name' => $gateway->name,
            'payment_type' => 'gateway',
            'payment_type_label' => 'Online Payment',
            'account_number' => null,
            'account_type' => null,
            'instructions' => null,
            'logo_url' => null,
            'requires_sender_number' => false,
            'gateway_id' => $gateway->getKey(),
            'gateway_slug' => $gateway->slug,
            'driver' => $gateway->driver,
            'reference' => $reference,
        ];
    }

    private function finishEvent(GatewayWebhookEvent $event, string $status, ?string $error = null): void
    {
        $event->status = $status;
        $event->error = $error !== null ? Str::limit($error, 1000, '') : null;
        $event->processed_at = now();
        $event->save();
    }

    private function frontendRedirect(
        string $outcome,
        ?GatewayCheckout $checkout,
        ?string $reason = null,
        ?string $orderNumber = null,
    ): string {
        $query = ['gateway' => $outcome];

        if ($orderNumber !== null) {
            $query['order'] = $orderNumber;
        }

        if ($reason !== null) {
            $query['reason'] = $reason;
        }

        $base = rtrim((string) config('billing.gateways.frontend_url'), '/');

        return $base.'/billing/payments?'.http_build_query($query);
    }
}
