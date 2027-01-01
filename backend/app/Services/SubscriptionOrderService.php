<?php

namespace App\Services;

use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Models\House;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class SubscriptionOrderService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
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
            return $this->expireForHouse($house);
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

            $expired += $this->inHouseContext(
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
                && $target !== SubscriptionOrderStatus::Expired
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
            throw InvalidOrderStatusTransitionException::expiredPayment();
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

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inHouseContext(House $house, Closure $callback): mixed
    {
        if (
            tenancy()->initialized
            && (string) tenant()->getTenantKey() === (string) $house->getKey()
        ) {
            return $callback();
        }

        $previousHouse = tenancy()->initialized ? tenant() : null;

        if ($previousHouse !== null) {
            tenancy()->end();
        }

        tenancy()->initialize($house);

        try {
            return $callback();
        } finally {
            tenancy()->end();

            if ($previousHouse instanceof House) {
                tenancy()->initialize($previousHouse);
            }
        }
    }
}
