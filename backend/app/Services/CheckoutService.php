<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PendingCheckoutExistsException;
use App\Exceptions\RenewalException;
use App\Models\Feature;
use App\Models\House;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    private const CURRENCY = 'BDT';

    public function __construct(
        private readonly CouponService $coupons,
        private readonly AuditLogService $auditLog,
        private readonly SubscriptionOrderService $orders,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(int $planId, string $billingCycle, ?string $couponCode): array
    {
        $checkout = $this->buildCheckout($planId, $billingCycle, $couponCode);

        return $this->checkoutPayload($checkout);
    }

    public function confirm(
        int $planId,
        string $billingCycle,
        ?string $couponCode,
        User $actor,
        House $house,
    ): SubscriptionOrder {
        return $this->createOrder(
            $planId,
            $billingCycle,
            $couponCode,
            $actor,
            $house,
            SubscriptionOrder::TYPE_NEW,
            null,
            null,
        );
    }

    public function confirmRenewal(
        Subscription $subscription,
        string $billingCycle,
        ?string $couponCode,
        User $actor,
        House $house,
    ): SubscriptionOrder {
        return $this->createOrder(
            $subscription->plan_id,
            $billingCycle,
            $couponCode,
            $actor,
            $house,
            SubscriptionOrder::TYPE_RENEWAL,
            $subscription->getKey(),
            null,
        );
    }

    public function confirmPlanChange(
        int $planId,
        string $billingCycle,
        ?string $couponCode,
        User $actor,
        House $house,
        int $planChangeId,
    ): SubscriptionOrder {
        return $this->createOrder(
            $planId,
            $billingCycle,
            $couponCode,
            $actor,
            $house,
            SubscriptionOrder::TYPE_PLAN_CHANGE,
            null,
            $planChangeId,
        );
    }

    private function createOrder(
        int $planId,
        string $billingCycle,
        ?string $couponCode,
        User $actor,
        House $house,
        string $orderType,
        ?int $renewalSubscriptionId,
        ?int $planChangeId = null,
    ): SubscriptionOrder {
        return DB::transaction(function () use (
            $planId,
            $billingCycle,
            $couponCode,
            $actor,
            $house,
            $orderType,
            $renewalSubscriptionId,
            $planChangeId,
        ): SubscriptionOrder {
            $lockedHouse = House::query()
                ->whereKey($house->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->orders->expireOverdueOrders($lockedHouse);

            if ($orderType === SubscriptionOrder::TYPE_RENEWAL) {
                $this->subscriptions->expireOverdueSubscriptions($lockedHouse);

                $lockedSubscription = $renewalSubscriptionId === null
                    ? null
                    : Subscription::query()
                        ->whereKey($renewalSubscriptionId)
                        ->where('house_id', $lockedHouse->getKey())
                        ->lockForUpdate()
                        ->first();

                if ($lockedSubscription === null) {
                    throw new RenewalException('The subscription to renew could not be found.');
                }

                $status = $lockedSubscription->statusEnum();

                if (! in_array($status, [
                    SubscriptionStatus::Active,
                    SubscriptionStatus::Trialing,
                    SubscriptionStatus::Expired,
                ], true)) {
                    throw RenewalException::notRenewable($status);
                }

                $hasPendingRenewal = SubscriptionOrder::query()
                    ->withoutGlobalScope(HouseScope::class)
                    ->where('house_id', $lockedHouse->getKey())
                    ->where('order_type', SubscriptionOrder::TYPE_RENEWAL)
                    ->where('renewal_subscription_id', $lockedSubscription->getKey())
                    ->whereIn('status', [
                        SubscriptionOrderStatus::PendingPayment->value,
                        SubscriptionOrderStatus::PaymentSubmitted->value,
                    ])
                    ->exists();

                if ($hasPendingRenewal) {
                    throw RenewalException::pendingRenewal();
                }
            }

            $hasPendingOrder = SubscriptionOrder::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('house_id', $lockedHouse->getKey())
                ->whereIn('status', [
                    SubscriptionOrderStatus::PendingPayment->value,
                    SubscriptionOrderStatus::PaymentSubmitted->value,
                ])
                ->exists();

            if ($hasPendingOrder) {
                throw new PendingCheckoutExistsException;
            }

            $checkout = $this->buildCheckout($planId, $billingCycle, $couponCode);
            $plan = $checkout['plan'];
            $price = $checkout['price'];
            $coupon = $checkout['coupon'];

            $planSnapshot = $this->planSnapshot($plan);
            $pricingSnapshot = $this->pricingSnapshot($checkout);

            $order = SubscriptionOrder::create([
                'order_number' => $this->generateOrderNumber(),
                'house_id' => $lockedHouse->getKey(),
                'user_id' => $actor->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'coupon_id' => $coupon['id'] ?? null,
                'status' => SubscriptionOrderStatus::PendingPayment,
                'order_type' => $orderType,
                'renewal_subscription_id' => $renewalSubscriptionId,
                'plan_change_id' => $planChangeId,
                'billing_cycle' => $checkout['billing_cycle'],
                'duration_days' => $checkout['duration_days'],
                'currency' => self::CURRENCY,
                'plan_price' => $checkout['plan_price'],
                'plan_discount' => $checkout['plan_discount'],
                'subtotal' => $checkout['subtotal'],
                'coupon_code' => $coupon['code'] ?? null,
                'coupon_discount' => $checkout['coupon_discount'],
                'tax_amount' => $checkout['tax_amount'],
                'total_amount' => $checkout['total'],
                'expires_at' => now()->addHours(SubscriptionOrder::expiryHours()),
                'plan_snapshot' => $planSnapshot,
                'pricing_snapshot' => $pricingSnapshot,
            ]);

            $this->auditLog->record(
                'subscription_order.created',
                $order,
                [],
                [
                    'order_number' => $order->order_number,
                    'status' => $order->status->value,
                    'order_type' => $order->order_type,
                    'renewal_subscription_id' => $order->renewal_subscription_id,
                    'plan_change_id' => $order->plan_change_id,
                    'plan_id' => $order->plan_id,
                    'plan_slug' => $plan->slug,
                    'billing_cycle' => $order->billing_cycle,
                    'duration_days' => $order->duration_days,
                    'plan_price' => $order->plan_price,
                    'plan_discount' => $order->plan_discount,
                    'subtotal' => $order->subtotal,
                    'coupon_code' => $order->coupon_code,
                    'coupon_discount' => $order->coupon_discount,
                    'tax_amount' => $order->tax_amount,
                    'total_amount' => $order->total_amount,
                    'expires_at' => $order->expires_at?->toIso8601String(),
                ],
                $actor,
            );

            return $order->load(['plan', 'planPrice', 'coupon']);
        });
    }

    /**
     * @return array{
     *     plan: Plan,
     *     price: PlanPrice,
     *     coupon: array{id: int, code: string, discount_type: string, discount_value: string, discount: string}|null,
     *     billing_cycle: string,
     *     duration_days: int,
     *     plan_price: string,
     *     plan_discount: string,
     *     subtotal: string,
     *     coupon_discount: string,
     *     total_discount: string,
     *     tax_amount: string,
     *     total: string
     * }
     */
    private function buildCheckout(int $planId, string $billingCycle, ?string $couponCode): array
    {
        $cycle = BillingCycle::tryFrom($billingCycle);

        if ($cycle === null) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['The selected billing cycle is invalid.'],
            ]);
        }

        $plan = Plan::query()
            ->purchasable()
            ->whereKey($planId)
            ->with([
                'prices' => fn ($query) => $query
                    ->where('is_current', true)
                    ->orderBy('id'),
                'features' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('name'),
                'limits' => fn ($query) => $query->orderBy('key'),
            ])
            ->first();

        if ($plan === null) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected plan is not available for purchase.'],
            ]);
        }

        $price = $plan->prices->first(
            fn (PlanPrice $planPrice): bool => $planPrice->billing_cycle === $cycle,
        );

        if ($price === null) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['The selected billing cycle is not available for this plan.'],
            ]);
        }

        $planPrice = $price->price;
        $planDiscount = $price->discount;
        $subtotal = Money::subtract($planPrice, $planDiscount);
        $coupon = $this->coupons->apply($couponCode, $subtotal);
        $couponDiscount = $coupon['discount'] ?? '0.00';
        $taxAmount = '0.00';
        $total = Money::subtract($subtotal, $couponDiscount);
        $totalDiscount = Money::add($planDiscount, $couponDiscount);

        return [
            'plan' => $plan,
            'price' => $price,
            'coupon' => $coupon,
            'billing_cycle' => $cycle->value,
            'duration_days' => $price->duration_days,
            'plan_price' => $planPrice,
            'plan_discount' => $planDiscount,
            'subtotal' => $subtotal,
            'coupon_discount' => $couponDiscount,
            'total_discount' => $totalDiscount,
            'tax_amount' => $taxAmount,
            'total' => $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $checkout
     * @return array<string, mixed>
     */
    private function checkoutPayload(array $checkout): array
    {
        /** @var Plan $plan */
        $plan = $checkout['plan'];
        /** @var array{id: int, code: string, discount_type: string, discount_value: string, discount: string}|null $coupon */
        $coupon = $checkout['coupon'];

        return [
            'plan' => [
                'id' => $plan->getKey(),
                'name' => $plan->name,
                'slug' => $plan->slug,
                'description' => $plan->description,
            ],
            'billing_cycle' => $checkout['billing_cycle'],
            'duration_days' => $checkout['duration_days'],
            'plan_price' => $checkout['plan_price'],
            'plan_discount' => $checkout['plan_discount'],
            'subtotal' => $checkout['subtotal'],
            'coupon' => $coupon === null ? null : [
                'code' => $coupon['code'],
                'discount_type' => $coupon['discount_type'],
                'discount_value' => $coupon['discount_value'],
                'discount' => $coupon['discount'],
            ],
            'coupon_discount' => $checkout['coupon_discount'],
            'total_discount' => $checkout['total_discount'],
            'tax_amount' => $checkout['tax_amount'],
            'total' => $checkout['total'],
            'currency' => self::CURRENCY,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function planSnapshot(Plan $plan): array
    {
        $limits = $plan->limits
            ->mapWithKeys(fn (PlanLimit $limit): array => [$limit->key => $limit->value])
            ->all();

        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'features' => $plan->features
                ->map(fn (Feature $feature): array => [
                    'id' => $feature->getKey(),
                    'name' => $feature->name,
                    'slug' => $feature->slug,
                ])
                ->values()
                ->all(),
            'limits' => $limits === [] ? (object) [] : $limits,
        ];
    }

    /**
     * @param  array<string, mixed>  $checkout
     * @return array<string, mixed>
     */
    private function pricingSnapshot(array $checkout): array
    {
        /** @var PlanPrice $price */
        $price = $checkout['price'];
        /** @var array{id: int, code: string, discount_type: string, discount_value: string, discount: string}|null $coupon */
        $coupon = $checkout['coupon'];

        return [
            'plan_price_id' => $price->getKey(),
            'price_version' => $price->version,
            'billing_cycle' => $checkout['billing_cycle'],
            'plan_price' => $price->price,
            'plan_discount' => $price->discount,
            'duration_days' => $checkout['duration_days'],
            'coupon' => $coupon === null ? null : [
                'code' => $coupon['code'],
                'discount_type' => $coupon['discount_type'],
                'discount_value' => $coupon['discount_value'],
                'discount' => $coupon['discount'],
            ],
            'subtotal' => $checkout['subtotal'],
            'coupon_discount' => $checkout['coupon_discount'],
            'tax_amount' => $checkout['tax_amount'],
            'total' => $checkout['total'],
        ];
    }

    private function generateOrderNumber(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $orderNumber = 'SO-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));

            if (! SubscriptionOrder::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('order_number', $orderNumber)
                ->exists()) {
                return $orderNumber;
            }
        }

        throw new \RuntimeException('Unable to generate a unique order number.');
    }
}
