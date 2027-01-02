<?php

namespace App\Services;

use App\Enums\GatewayCheckoutStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\GatewayException;
use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\House;
use App\Models\PaymentGateway;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionAutoRenewal;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Support\Gateways\GatewayChargeResult;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AutoRenewalService
{
    public function __construct(
        private readonly PaymentGatewayManager $manager,
        private readonly HouseContextRunner $context,
        private readonly RenewalService $renewals,
        private readonly SubscriptionOrderService $orders,
        private readonly GatewayPaymentService $payments,
        private readonly SubscriptionGraceService $grace,
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
    ) {}

    public function findForSubscription(Subscription $subscription): ?SubscriptionAutoRenewal
    {
        return SubscriptionAutoRenewal::query()
            ->where('subscription_id', $subscription->getKey())
            ->first();
    }

    public function enable(
        Subscription $subscription,
        PaymentGateway $gateway,
        User $actor,
        House $house,
    ): SubscriptionAutoRenewal {
        if ((string) $subscription->house_id !== (string) $house->getKey()) {
            throw new ModelNotFoundException;
        }

        $status = $subscription->statusEnum();

        if (! in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            throw ValidationException::withMessages([
                'subscription' => ['Only active subscriptions can enable automatic renewal.'],
            ]);
        }

        $driver = $this->manager->driver($gateway);

        if (! $driver->supportsRecurring()) {
            throw GatewayException::notRecurring();
        }

        if (! $gateway->is_active) {
            throw GatewayException::inactive();
        }

        if (! $gateway->hasRequiredCredentials()) {
            throw GatewayException::notConfigured();
        }

        $token = GatewayPaymentToken::query()
            ->where('payment_gateway_id', $gateway->getKey())
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();

        if ($token === null) {
            throw GatewayException::tokenMissing();
        }

        return DB::transaction(function () use ($subscription, $gateway, $actor, $house, $token): SubscriptionAutoRenewal {
            $schedule = SubscriptionAutoRenewal::query()
                ->where('subscription_id', $subscription->getKey())
                ->lockForUpdate()
                ->first();

            $oldValues = $schedule === null ? [] : [
                'is_enabled' => (bool) $schedule->is_enabled,
                'payment_gateway_id' => $schedule->payment_gateway_id,
                'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
                'attempt_count' => (int) $schedule->attempt_count,
            ];

            $nextCharge = $subscription->end_date?->toDateString() ?? now()->toDateString();
            $maxAttempts = max(1, (int) config('billing.gateways.auto_renewal_max_attempts', 3));
            $keepRetrySchedule = $schedule !== null
                && $schedule->is_enabled
                && $schedule->attempt_count > 0
                && $schedule->attempt_count < $maxAttempts
                && $schedule->next_charge_at !== null;

            if ($schedule === null) {
                $schedule = SubscriptionAutoRenewal::create([
                    'house_id' => (string) $house->getKey(),
                    'subscription_id' => $subscription->getKey(),
                    'payment_gateway_id' => $gateway->getKey(),
                    'gateway_payment_token_id' => $token->getKey(),
                    'is_enabled' => true,
                    'next_charge_at' => $nextCharge,
                    'attempt_count' => 0,
                    'last_failure_reason' => null,
                    'created_by' => $actor->getKey(),
                ]);
            } else {
                $schedule->payment_gateway_id = $gateway->getKey();
                $schedule->gateway_payment_token_id = $token->getKey();
                $schedule->is_enabled = true;
                $schedule->next_charge_at = $keepRetrySchedule
                    ? $schedule->next_charge_at
                    : $nextCharge;
                $schedule->attempt_count = $keepRetrySchedule ? $schedule->attempt_count : 0;
                $schedule->last_failure_reason = null;
                $schedule->save();
            }

            $this->auditLog->record(
                'auto_renewal.enabled',
                $schedule,
                $oldValues,
                [
                    'is_enabled' => true,
                    'subscription_id' => $subscription->getKey(),
                    'house_id' => (string) $house->getKey(),
                    'payment_gateway_id' => $gateway->getKey(),
                    'gateway_payment_token_id' => $token->getKey(),
                    'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
                    'attempt_count' => (int) $schedule->attempt_count,
                    'supports_recurring' => true,
                ],
                $actor,
            );

            return $schedule->refresh();
        });
    }

    public function disable(Subscription $subscription, User $actor): SubscriptionAutoRenewal
    {
        return DB::transaction(function () use ($subscription, $actor): SubscriptionAutoRenewal {
            $schedule = SubscriptionAutoRenewal::query()
                ->where('subscription_id', $subscription->getKey())
                ->lockForUpdate()
                ->first();

            if ($schedule === null) {
                throw new ModelNotFoundException;
            }

            $oldEnabled = (bool) $schedule->is_enabled;
            $oldNext = $schedule->next_charge_at?->format('Y-m-d');

            $schedule->is_enabled = false;
            $schedule->next_charge_at = null;
            $schedule->save();

            $this->auditLog->record(
                'auto_renewal.disabled',
                $schedule,
                [
                    'is_enabled' => $oldEnabled,
                    'next_charge_at' => $oldNext,
                ],
                [
                    'is_enabled' => false,
                    'next_charge_at' => null,
                    'subscription_id' => $subscription->getKey(),
                    'house_id' => (string) $subscription->house_id,
                ],
                $actor,
            );

            return $schedule->refresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(SubscriptionAutoRenewal $schedule): array
    {
        $schedule->loadMissing(['gateway', 'token']);
        $gateway = $schedule->gateway;
        $supportsRecurring = false;

        if ($gateway !== null) {
            try {
                $supportsRecurring = $this->manager->driver($gateway)->supportsRecurring();
            } catch (GatewayException) {
                $supportsRecurring = false;
            }
        }

        return [
            'id' => $schedule->getKey(),
            'subscription_id' => $schedule->subscription_id,
            'is_enabled' => (bool) $schedule->is_enabled,
            'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
            'attempt_count' => (int) $schedule->attempt_count,
            'last_attempt_at' => $schedule->last_attempt_at?->toIso8601String(),
            'last_failure_reason' => $schedule->last_failure_reason,
            'supports_recurring' => $supportsRecurring,
            'gateway' => $gateway === null ? null : [
                'id' => $gateway->getKey(),
                'name' => $gateway->name,
                'slug' => $gateway->slug,
                'supports_recurring' => $supportsRecurring,
            ],
            'token' => $schedule->token === null ? null : [
                'id' => $schedule->token->getKey(),
                'label' => $schedule->token->label,
                'created_at' => $schedule->token->created_at?->toIso8601String(),
            ],
            'updated_at' => $schedule->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Process every enabled schedule that is due today or earlier.
     *
     * @return array{processed: int, succeeded: int, failed: int}
     */
    public function processDue(): array
    {
        $today = now()->toDateString();

        $ids = SubscriptionAutoRenewal::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('is_enabled', true)
            ->whereNotNull('next_charge_at')
            ->whereDate('next_charge_at', '<=', $today)
            ->orderBy('id')
            ->pluck('id');

        $summary = ['processed' => 0, 'succeeded' => 0, 'failed' => 0];

        foreach ($ids as $id) {
            $schedule = SubscriptionAutoRenewal::query()
                ->withoutGlobalScope(HouseScope::class)
                ->find($id);

            if ($schedule === null) {
                continue;
            }

            $house = House::query()->find($schedule->house_id);

            if ($house === null || ! $house->isActive()) {
                continue;
            }

            try {
                $outcome = $this->context->run(
                    $house,
                    fn (): string => DB::transaction(fn (): string => $this->processSchedule((int) $id, $house)),
                );
            } catch (Throwable $exception) {
                report($exception);
                $outcome = 'failed';
            }

            if ($outcome === 'skipped') {
                continue;
            }

            $summary['processed']++;

            if ($outcome === 'succeeded') {
                $summary['succeeded']++;
            } elseif ($outcome === 'failed') {
                $summary['failed']++;
            }
        }

        return $summary;
    }

    private function processSchedule(int $scheduleId, House $house): string
    {
        $schedule = SubscriptionAutoRenewal::query()
            ->whereKey($scheduleId)
            ->lockForUpdate()
            ->first();

        $today = now()->toDateString();

        if (
            $schedule === null
            || ! $schedule->is_enabled
            || $schedule->next_charge_at === null
            || $schedule->next_charge_at->format('Y-m-d') > $today
        ) {
            return 'skipped';
        }

        $subscription = Subscription::query()
            ->whereKey($schedule->subscription_id)
            ->lockForUpdate()
            ->first();

        if ($subscription === null) {
            $this->recordScheduleFailure($schedule, 'Subscription could not be found.', null, null, true);

            return 'failed';
        }

        $actor = $this->resolveActor($schedule, $house);

        if ($actor === null) {
            $this->recordScheduleFailure($schedule, 'No active member can authorize the automatic renewal.', $subscription, null, true);

            return 'failed';
        }

        $gateway = PaymentGateway::query()->find($schedule->payment_gateway_id);

        if ($gateway === null || ! $gateway->is_active) {
            $this->recordScheduleFailure($schedule, 'The payment gateway is not available.', $subscription, null, true);

            return 'failed';
        }

        try {
            $driver = $this->manager->driver($gateway);
        } catch (GatewayException) {
            $this->recordScheduleFailure($schedule, 'The payment gateway driver is not available.', $subscription, null, true);

            return 'failed';
        }

        if (! $driver->supportsRecurring()) {
            $this->recordScheduleFailure($schedule, 'This payment gateway does not support recurring payments.', $subscription, null, true);

            return 'failed';
        }

        if (! $gateway->hasRequiredCredentials()) {
            $this->recordScheduleFailure($schedule, 'The payment gateway is not fully configured.', $subscription, null, true);

            return 'failed';
        }

        $token = $schedule->gateway_payment_token_id !== null
            ? GatewayPaymentToken::query()->find($schedule->gateway_payment_token_id)
            : null;

        if (
            $token === null
            || ! $token->is_active
            || (int) $token->payment_gateway_id !== (int) $gateway->getKey()
        ) {
            $this->recordScheduleFailure($schedule, 'The saved recurring payment token is not available.', $subscription, null, true);

            return 'failed';
        }

        $status = $subscription->statusEnum();

        if (! in_array($status, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
            SubscriptionStatus::Expired,
        ], true)) {
            $this->recordScheduleFailure($schedule, 'The subscription is not in a renewable status.', $subscription, null, true);

            return 'failed';
        }

        $billingCycle = $subscription->billing_cycle instanceof \BackedEnum
            ? (string) $subscription->billing_cycle->value
            : (string) $subscription->billing_cycle;

        $order = null;

        try {
            $order = $this->renewals->confirm($subscription->refresh(), $billingCycle, null, $actor, $house);
        } catch (Throwable $exception) {
            $reason = $exception instanceof HttpResponseException
                ? 'A renewal order could not be created.'
                : ($exception->getMessage() !== '' ? $exception->getMessage() : 'A renewal order could not be created.');

            $this->recordScheduleFailure($schedule, $reason, $subscription, null, true);

            return 'failed';
        }

        $reference = $this->generateReference();
        $checkout = GatewayCheckout::create([
            'reference' => $reference,
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => $order->getKey(),
            'payment_gateway_id' => $gateway->getKey(),
            'user_id' => $actor->getKey(),
            'amount' => $order->total_amount,
            'currency' => $order->currency,
            'status' => GatewayCheckoutStatus::Pending,
            'attempt_number' => (int) $schedule->attempt_count + 1,
            'request_payload' => [
                'order_number' => $order->order_number,
                'schedule_id' => $schedule->getKey(),
                'source' => 'auto_renewal',
            ],
            'initiated_at' => now(),
        ]);

        $schedule->last_attempt_at = now();
        $schedule->save();

        try {
            $charge = $driver->chargeRecurring($gateway, $token, $order, $reference);
        } catch (Throwable $exception) {
            $charge = GatewayChargeResult::failed(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'The automatic charge failed.',
            );
        }

        if (! $charge->successful) {
            $reason = $charge->failureReason ?? 'The automatic charge failed.';

            $this->payments->markFailed($checkout, $reason, 'failed', $actor);
            $this->cancelOrderQuietly($order, $actor);
            $this->recordScheduleFailure($schedule, $reason, $subscription, $order, false);

            return 'failed';
        }

        try {
            $result = $this->payments->applyCharge($checkout, $charge, $actor);
        } catch (Throwable $exception) {
            $reason = $exception->getMessage() !== '' ? $exception->getMessage() : 'The automatic charge could not be applied.';

            $this->payments->markFailed($checkout->refresh(), $reason, 'failed', $actor);
            $this->cancelOrderQuietly($order, $actor);
            $this->recordScheduleFailure($schedule, $reason, $subscription, $order, false);

            return 'failed';
        }

        $schedule->refresh();

        $this->auditLog->record(
            'auto_renewal.succeeded',
            $schedule,
            [],
            [
                'subscription_id' => $subscription->getKey(),
                'house_id' => (string) $house->getKey(),
                'payment_gateway_id' => $gateway->getKey(),
                'order_id' => $order->getKey(),
                'order_number' => $result['order_number'],
                'payment_id' => $result['payment']->getKey(),
                'transaction_id' => $result['payment']->transaction_id,
                'amount' => $order->total_amount,
                'currency' => $order->currency,
                'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
            ],
            $actor,
        );

        return 'succeeded';
    }

    private function cancelOrderQuietly(SubscriptionOrder $order, ?User $actor): void
    {
        try {
            $fresh = SubscriptionOrder::query()->find($order->getKey());

            if ($fresh === null || $fresh->status !== SubscriptionOrderStatus::PendingPayment) {
                return;
            }

            $this->orders->transition($fresh, SubscriptionOrderStatus::Cancelled, $actor);
        } catch (Throwable) {
            // The order may already be expired/cancelled; leave it untouched.
        }
    }

    private function recordScheduleFailure(
        SubscriptionAutoRenewal $schedule,
        string $reason,
        ?Subscription $subscription,
        ?SubscriptionOrder $order,
        bool $notify,
    ): void {
        $attempts = (int) $schedule->attempt_count + 1;
        $maxAttempts = max(1, (int) config('billing.gateways.auto_renewal_max_attempts', 3));
        $delays = array_values(array_map('intval', (array) config('billing.gateways.auto_renewal_retry_delays', [1, 3, 7])));
        $oldAttempts = (int) $schedule->attempt_count;
        $oldNext = $schedule->next_charge_at?->format('Y-m-d');
        $oldEnabled = (bool) $schedule->is_enabled;

        $schedule->attempt_count = $attempts;
        $schedule->last_attempt_at = now();
        $schedule->last_failure_reason = Str::limit($reason, 500, '');

        if ($attempts >= $maxAttempts) {
            $schedule->is_enabled = false;
            $schedule->next_charge_at = null;
        } else {
            $delay = $delays[min($attempts - 1, max(0, count($delays) - 1))] ?? 1;
            $schedule->next_charge_at = now()->startOfDay()->addDays(max(1, $delay));
        }

        $schedule->save();

        $this->auditLog->record(
            'auto_renewal.failed',
            $schedule,
            [
                'is_enabled' => $oldEnabled,
                'attempt_count' => $oldAttempts,
                'next_charge_at' => $oldNext,
            ],
            [
                'is_enabled' => (bool) $schedule->is_enabled,
                'attempt_count' => $attempts,
                'max_attempts' => $maxAttempts,
                'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
                'last_failure_reason' => $schedule->last_failure_reason,
                'subscription_id' => $schedule->subscription_id,
                'house_id' => (string) $schedule->house_id,
                'subscription_order_id' => $order?->getKey(),
            ],
        );

        if (! $notify) {
            return;
        }

        if ($order !== null) {
            $this->grace->applyForOrder($order, 'Automatic renewal failed: '.$reason, null);
        } elseif ($schedule->subscription_id !== null) {
            $current = $subscription ?? Subscription::query()->find($schedule->subscription_id);

            if ($current !== null) {
                $this->grace->applyForSubscription($current, 'Automatic renewal failed: '.$reason, null);
            }
        }

        $house = House::query()->find($schedule->house_id);

        if ($house === null) {
            return;
        }

        $this->notifications->notifyHouseMembers(
            $house,
            'payment.failed',
            'Automatic renewal failed',
            'Automatic renewal failed: '.$reason,
            [
                'entity_type' => 'auto_renewal',
                'entity_id' => $schedule->getKey(),
                'subscription_id' => $schedule->subscription_id,
                'attempt_count' => $attempts,
                'next_charge_at' => $schedule->next_charge_at?->format('Y-m-d'),
                'is_enabled' => (bool) $schedule->is_enabled,
                'failure_reason' => $schedule->last_failure_reason,
                'action_url' => rtrim((string) config('app.url'), '/').'/billing/subscription',
            ],
            'auto_renewal.failed:'.$schedule->getKey().':'.$attempts,
        );
    }

    private function resolveActor(SubscriptionAutoRenewal $schedule, House $house): ?User
    {
        if ($schedule->created_by !== null) {
            $user = User::query()->find($schedule->created_by);

            if ($user !== null && $user->is_active) {
                return $user;
            }
        }

        return $house->members()
            ->where('users.is_active', true)
            ->orderBy('users.id')
            ->first();
    }

    private function generateReference(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $reference = 'GAR-'.now()->format('Ymd').'-'.Str::upper(Str::random(10));

            $exists = GatewayCheckout::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('reference', $reference)
                ->exists();

            if (! $exists) {
                return $reference;
            }
        }

        return 'GAR-'.now()->format('Ymd').'-'.Str::upper(Str::random(12));
    }
}
