<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Events\PaymentApproved;
use App\Exceptions\PaymentVerificationException;
use App\Models\House;
use App\Models\PaymentSubmission;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Notifications\PaymentApprovedNotification;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Unified payment approval used by both manual Super Admin verification and
 * verified automatic gateway payments.
 */
class PaymentApprovalService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly SubscriptionOrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceService $invoices,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Approve a pending payment inside the caller's House context and transaction.
     *
     * @return array{payment: PaymentSubmission, order_number: string}
     */
    public function approve(
        PaymentSubmission $payment,
        ?User $actor,
        string $source = 'manual',
    ): array {
        return DB::transaction(function () use ($payment, $actor, $source): array {
            $lockedPayment = PaymentSubmission::query()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $status = $this->status($lockedPayment);

            if ($status !== PaymentStatus::PendingVerification) {
                throw PaymentVerificationException::alreadyProcessed($status);
            }

            $order = SubscriptionOrder::query()
                ->whereKey($lockedPayment->subscription_order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                Money::compare((string) $lockedPayment->amount, (string) $order->total_amount) !== 0
                || (string) $lockedPayment->currency !== (string) $order->currency
            ) {
                throw PaymentVerificationException::amountMismatch();
            }

            $paidOrder = $this->orders->markPaid($order, $actor);
            $previousStatus = $status->value;
            $verifiedAt = now();

            $lockedPayment->status = PaymentStatus::Approved;
            $lockedPayment->verified_by = $source === 'manual' ? $actor?->getKey() : null;
            $lockedPayment->verified_at = $verifiedAt;
            $lockedPayment->rejection_reason = null;
            $lockedPayment->save();

            if ($paidOrder->isPlanChange()) {
                $this->subscriptions->applyApprovedPlanChange($paidOrder, $lockedPayment, $actor);
            } else {
                $this->subscriptions->activateFromPaidOrder($paidOrder, $lockedPayment, $actor);
            }

            $this->invoices->generateForApprovedPayment($lockedPayment->refresh(), $actor);

            $this->auditLog->record(
                'payment.approved',
                $lockedPayment,
                ['status' => $previousStatus],
                [
                    'status' => PaymentStatus::Approved->value,
                    'previous_status' => $previousStatus,
                    'new_status' => PaymentStatus::Approved->value,
                    'verification_source' => $source,
                    'house_id' => (string) $lockedPayment->house_id,
                    'subscription_order_id' => $lockedPayment->subscription_order_id,
                    'order_number' => $paidOrder->order_number,
                    'payment_method_id' => $lockedPayment->payment_method_id,
                    'payment_gateway_id' => $lockedPayment->payment_gateway_id,
                    'channel' => $lockedPayment->channel,
                    'amount' => $lockedPayment->amount,
                    'currency' => $lockedPayment->currency,
                    'transaction_id' => $lockedPayment->transaction_id,
                    'verified_by' => $source === 'manual' ? $actor?->getKey() : null,
                    'verified_at' => $verifiedAt->toIso8601String(),
                    'rejection_reason' => null,
                ],
                $actor,
            );

            $house = House::query()->findOrFail($lockedPayment->house_id);

            $this->notifications->notifyHouseMembers(
                $house,
                'payment.approved',
                'Payment approved',
                "Payment for order {$paidOrder->order_number} has been approved.",
                [
                    'entity_type' => 'payment',
                    'entity_id' => $lockedPayment->getKey(),
                    'payment_id' => $lockedPayment->getKey(),
                    'order_id' => $paidOrder->getKey(),
                    'order_number' => $paidOrder->order_number,
                    'action_url' => rtrim((string) config('app.url'), '/').'/billing/payments',
                ],
                'payment.approved:'.$lockedPayment->getKey(),
            );

            return [
                'payment' => $lockedPayment->refresh(),
                'order_number' => $paidOrder->order_number,
            ];
        });
    }

    /**
     * Run post-commit effects for an approved payment.
     */
    public function finalize(House $house, PaymentSubmission $payment, string $orderNumber): void
    {
        PaymentApproved::dispatch($payment);

        $members = $house->members()
            ->where('users.is_active', true)
            ->get();

        if ($members->isEmpty()) {
            return;
        }

        Notification::send($members, new PaymentApprovedNotification($payment, $orderNumber));
    }

    private function status(PaymentSubmission $payment): PaymentStatus
    {
        return $payment->status instanceof PaymentStatus
            ? $payment->status
            : PaymentStatus::from((string) $payment->status);
    }
}
