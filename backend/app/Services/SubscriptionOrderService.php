<?php

namespace App\Services;

use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Models\House;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SubscriptionOrderService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly HouseContextRunner $context,
    ) {}

    /**
     * Expire unpaid pending orders whose expiry time has passed.
     *
     * When no House is supplied, every House with overdue orders is processed
     * in its own tenancy context so House-scoped models and guards stay intact.
     */
    public function expireOverdueOrders(?House $house = null): int
    {
        if ($house !== null) {
            return $this->context->run(
                $house,
                fn (): int => $this->expireForHouse($house),
            );
        }

        $houseIds = SubscriptionOrder::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('status', SubscriptionOrderStatus::PendingPayment->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->distinct()
            ->pluck('house_id');

        $expired = 0;

        foreach ($houseIds as $houseId) {
            $overdueHouse = House::query()->find($houseId);

            if ($overdueHouse === null || ! $overdueHouse->isActive()) {
                continue;
            }

            $expired += $this->context->run(
                $overdueHouse,
                fn (): int => $this->expireForHouse($overdueHouse),
            );
        }

        return $expired;
    }

    public function cancel(SubscriptionOrder $order, User $actor): SubscriptionOrder
    {
        $result = DB::transaction(function () use ($order, $actor): ?SubscriptionOrder {
            $locked = $this->lockOrder($order);

            if ($locked->status === SubscriptionOrderStatus::PendingPayment && $locked->isOverdue()) {
                $this->applyTransition(
                    $locked,
                    SubscriptionOrderStatus::Expired,
                    null,
                    'subscription_order.expired',
                );

                return null;
            }

            if ($locked->status !== SubscriptionOrderStatus::PendingPayment) {
                throw InvalidOrderStatusTransitionException::houseCancelNotAllowed($locked->status);
            }

            return $this->applyTransition(
                $locked,
                SubscriptionOrderStatus::Cancelled,
                $actor,
                'subscription_order.cancelled',
            );
        });

        if ($result === null) {
            throw InvalidOrderStatusTransitionException::expiredCancellation();
        }

        return $result;
    }

    public function markPaymentSubmitted(SubscriptionOrder $order, ?User $actor = null): SubscriptionOrder
    {
        return $this->transition($order, SubscriptionOrderStatus::PaymentSubmitted, $actor);
    }

    public function markPaid(SubscriptionOrder $order, ?User $actor = null): SubscriptionOrder
    {
        return $this->transition($order, SubscriptionOrderStatus::Paid, $actor);
    }

    public function transition(
        SubscriptionOrder $order,
        SubscriptionOrderStatus $target,
        ?User $actor = null,
    ): SubscriptionOrder {
        $event = match ($target) {
            SubscriptionOrderStatus::PaymentSubmitted => 'subscription_order.payment_submitted',
            SubscriptionOrderStatus::Paid => 'subscription_order.paid',
            SubscriptionOrderStatus::Cancelled => 'subscription_order.cancelled',
            SubscriptionOrderStatus::Expired => 'subscription_order.expired',
            default => 'subscription_order.updated',
        };

        $result = DB::transaction(function () use ($order, $target, $actor, $event): ?SubscriptionOrder {
            $locked = $this->lockOrder($order);

            if (
                $locked->status === SubscriptionOrderStatus::PendingPayment
                && in_array($target, [
                    SubscriptionOrderStatus::PaymentSubmitted,
                    SubscriptionOrderStatus::Cancelled,
                ], true)
                && $locked->isOverdue()
            ) {
                $this->applyTransition(
                    $locked,
                    SubscriptionOrderStatus::Expired,
                    null,
                    'subscription_order.expired',
                );

                return null;
            }

            if (! $locked->status->canTransitionTo($target)) {
                if (
                    $locked->status === SubscriptionOrderStatus::Expired
                    && $target === SubscriptionOrderStatus::PaymentSubmitted
                ) {
                    throw InvalidOrderStatusTransitionException::expiredPayment();
                }

                throw InvalidOrderStatusTransitionException::notAllowed($locked->status, $target);
            }

            return $this->applyTransition($locked, $target, $actor, $event);
        });

        if ($result === null) {
            throw $target === SubscriptionOrderStatus::Cancelled
                ? InvalidOrderStatusTransitionException::expiredCancellation()
                : InvalidOrderStatusTransitionException::expiredPayment();
        }

        return $result;
    }

    private function expireForHouse(House $house): int
    {
        return DB::transaction(function () use ($house): int {
            $orders = SubscriptionOrder::query()
                ->where('house_id', $house->getTenantKey())
                ->where('status', SubscriptionOrderStatus::PendingPayment->value)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($orders as $order) {
                $this->applyTransition(
                    $order,
                    SubscriptionOrderStatus::Expired,
                    null,
                    'subscription_order.expired',
                );
            }

            return $orders->count();
        });
    }

    private function lockOrder(SubscriptionOrder $order): SubscriptionOrder
    {
        return SubscriptionOrder::query()
            ->whereKey($order->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function applyTransition(
        SubscriptionOrder $order,
        SubscriptionOrderStatus $target,
        ?User $actor,
        string $event,
    ): SubscriptionOrder {
        $from = $order->status;

        $order->status = $target;
        $order->save();

        if (in_array($target, [
            SubscriptionOrderStatus::Cancelled,
            SubscriptionOrderStatus::Expired,
        ], true)) {
            $this->cancelPendingPlanChange($order, $actor, $target->value);
        }

        $this->auditLog->record(
            $event,
            $order,
            ['status' => $from->value],
            [
                'status' => $target->value,
                'order_number' => $order->order_number,
                'expires_at' => $order->expires_at?->toIso8601String(),
            ],
            $actor,
        );

        return $order;
    }

    private function cancelPendingPlanChange(SubscriptionOrder $order, ?User $actor, string $reason): void
    {
        if (! $order->isPlanChange() || $order->plan_change_id === null) {
            return;
        }

        $change = SubscriptionPlanChange::query()
            ->whereKey($order->plan_change_id)
            ->lockForUpdate()
            ->first();

        if ($change === null || $change->status !== SubscriptionPlanChange::STATUS_PENDING_PAYMENT) {
            return;
        }

        $previousStatus = $change->status;
        $change->markCancelled($actor);

        $this->auditLog->record(
            'subscription_plan_change.cancelled',
            $change,
            ['status' => $previousStatus],
            [
                'status' => SubscriptionPlanChange::STATUS_CANCELLED,
                'cancellation_reason' => $reason,
                'subscription_order_id' => $order->getKey(),
                'cancelled_by' => $actor?->getKey(),
                'cancelled_at' => $change->cancelled_at?->toIso8601String(),
            ],
            $actor,
        );
    }
}
