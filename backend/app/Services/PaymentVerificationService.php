<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Events\PaymentApproved;
use App\Events\PaymentRejected;
use App\Exceptions\PaymentVerificationException;
use App\Models\House;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use App\Notifications\PaymentApprovedNotification;
use App\Support\Money;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class PaymentVerificationService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly SubscriptionOrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceService $invoices,
        private readonly NotificationService $notifications,
    ) {}

    public function approve(int $paymentId, User $actor): PaymentSubmission
    {
        $house = $this->resolveHouse($paymentId);

        /** @var array{0: PaymentSubmission, 1: string} $result */
        $result = $this->inHouseContext($house, function () use ($house, $paymentId, $actor): array {
            return DB::transaction(function () use ($house, $paymentId, $actor): array {
                $payment = $this->lockPayment($paymentId);
                $status = $this->status($payment);

                if ($status !== PaymentStatus::PendingVerification) {
                    throw PaymentVerificationException::alreadyProcessed($status);
                }

                $order = SubscriptionOrder::query()
                    ->whereKey($payment->subscription_order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    Money::compare((string) $payment->amount, (string) $order->total_amount) !== 0
                    || (string) $payment->currency !== (string) $order->currency
                ) {
                    throw PaymentVerificationException::amountMismatch();
                }

                $paidOrder = $this->orders->markPaid($order, $actor);
                $previousStatus = $status->value;
                $verifiedAt = now();

                $payment->status = PaymentStatus::Approved;
                $payment->verified_by = $actor->getKey();
                $payment->verified_at = $verifiedAt;
                $payment->rejection_reason = null;
                $payment->save();

                if ($paidOrder->isPlanChange()) {
                    $this->subscriptions->applyApprovedPlanChange($paidOrder, $payment, $actor);
                } else {
                    $this->subscriptions->activateFromPaidOrder($paidOrder, $payment, $actor);
                }
                $this->invoices->generateForApprovedPayment($payment->refresh(), $actor);

                $this->auditLog->record(
                    'payment.approved',
                    $payment,
                    ['status' => $previousStatus],
                    [
                        'status' => PaymentStatus::Approved->value,
                        'previous_status' => $previousStatus,
                        'new_status' => PaymentStatus::Approved->value,
                        'house_id' => (string) $payment->house_id,
                        'subscription_order_id' => $payment->subscription_order_id,
                        'order_number' => $paidOrder->order_number,
                        'payment_method_id' => $payment->payment_method_id,
                        'amount' => $payment->amount,
                        'currency' => $payment->currency,
                        'transaction_id' => $payment->transaction_id,
                        'verified_by' => $actor->getKey(),
                        'verified_at' => $verifiedAt->toIso8601String(),
                        'rejection_reason' => null,
                    ],
                    $actor,
                );

                $this->notifications->notifyHouseMembers(
                    $house,
                    'payment.approved',
                    'Payment approved',
                    "Payment for order {$paidOrder->order_number} has been approved.",
                    [
                        'entity_type' => 'payment',
                        'entity_id' => $payment->getKey(),
                        'payment_id' => $payment->getKey(),
                        'order_id' => $paidOrder->getKey(),
                        'order_number' => $paidOrder->order_number,
                        'action_url' => rtrim((string) config('app.url'), '/').'/billing/payments',
                    ],
                    'payment.approved:'.$payment->getKey(),
                );

                return [$payment->refresh(), $paidOrder->order_number];
            });
        });

        $payment = $result[0];
        $orderNumber = $result[1];

        PaymentApproved::dispatch($payment);
        $this->notifyHouseAdmins($house, $payment, $orderNumber);

        return $payment;
    }

    public function reject(int $paymentId, string $reason, User $actor): PaymentSubmission
    {
        $house = $this->resolveHouse($paymentId);

        /** @var PaymentSubmission $payment */
        $payment = $this->inHouseContext($house, function () use ($house, $paymentId, $reason, $actor): PaymentSubmission {
            return DB::transaction(function () use ($house, $paymentId, $reason, $actor): PaymentSubmission {
                $payment = $this->lockPayment($paymentId);
                $status = $this->status($payment);

                if ($status !== PaymentStatus::PendingVerification) {
                    throw PaymentVerificationException::alreadyProcessed($status);
                }

                $previousStatus = $status->value;
                $verifiedAt = now();

                $payment->status = PaymentStatus::Rejected;
                $payment->verified_by = $actor->getKey();
                $payment->verified_at = $verifiedAt;
                $payment->rejection_reason = $reason;
                $payment->save();

                $order = SubscriptionOrder::query()
                    ->whereKey($payment->subscription_order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($order->isPlanChange() && $order->plan_change_id !== null) {
                    $change = SubscriptionPlanChange::query()
                        ->whereKey($order->plan_change_id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    $change->markRejected($actor);
                }

                $this->auditLog->record(
                    'payment.rejected',
                    $payment,
                    ['status' => $previousStatus],
                    [
                        'status' => PaymentStatus::Rejected->value,
                        'previous_status' => $previousStatus,
                        'new_status' => PaymentStatus::Rejected->value,
                        'house_id' => (string) $payment->house_id,
                        'subscription_order_id' => $payment->subscription_order_id,
                        'payment_method_id' => $payment->payment_method_id,
                        'amount' => $payment->amount,
                        'currency' => $payment->currency,
                        'transaction_id' => $payment->transaction_id,
                        'verified_by' => $actor->getKey(),
                        'verified_at' => $verifiedAt->toIso8601String(),
                        'rejection_reason' => $reason,
                    ],
                    $actor,
                );

                $this->notifications->notifyHouseMembers(
                    $house,
                    'payment.rejected',
                    'Payment rejected',
                    "Payment for order {$payment->subscription_order_id} was rejected: {$reason}",
                    [
                        'entity_type' => 'payment',
                        'entity_id' => $payment->getKey(),
                        'payment_id' => $payment->getKey(),
                        'order_id' => $payment->subscription_order_id,
                        'rejection_reason' => $reason,
                        'action_url' => rtrim((string) config('app.url'), '/').'/billing/payments',
                    ],
                    'payment.rejected:'.$payment->getKey(),
                );

                return $payment->refresh();
            });
        });

        PaymentRejected::dispatch($payment);

        return $payment;
    }

    private function resolveHouse(int $paymentId): House
    {
        $payment = PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($paymentId)
            ->firstOrFail();

        $house = House::query()->findOrFail($payment->house_id);

        if (! $house->isActive()) {
            throw PaymentVerificationException::houseInactive();
        }

        return $house;
    }

    private function lockPayment(int $paymentId): PaymentSubmission
    {
        return PaymentSubmission::query()
            ->whereKey($paymentId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function status(PaymentSubmission $payment): PaymentStatus
    {
        return $payment->status instanceof PaymentStatus
            ? $payment->status
            : PaymentStatus::from((string) $payment->status);
    }

    private function notifyHouseAdmins(House $house, PaymentSubmission $payment, string $orderNumber): void
    {
        $members = $house->members()
            ->where('users.is_active', true)
            ->get();

        if ($members->isEmpty()) {
            return;
        }

        Notification::send($members, new PaymentApprovedNotification($payment, $orderNumber));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inHouseContext(House $house, Closure $callback): mixed
    {
        $previousHouse = tenancy()->initialized ? tenant() : null;
        $previousTeamId = getPermissionsTeamId();

        if (
            $previousHouse instanceof House
            && (string) $previousHouse->getTenantKey() === (string) $house->getKey()
        ) {
            setPermissionsTeamId($house->getKey());

            try {
                return $callback();
            } finally {
                setPermissionsTeamId($previousTeamId);
            }
        }

        if ($previousHouse !== null) {
            tenancy()->end();
        }

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            return $callback();
        } finally {
            setPermissionsTeamId($previousTeamId);
            tenancy()->end();

            if ($previousHouse instanceof House) {
                tenancy()->initialize($previousHouse);
            }
        }
    }
}
