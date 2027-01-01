<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Services\PlanChangeService;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class PlanChangeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_change_preview_requires_authentication(): void
    {
        $this->postJson('/api/house/subscriptions/1/plan-change/preview', [
            'plan_id' => 2,
            'billing_cycle' => 'monthly',
        ])->assertUnauthorized();
    }

    public function test_plan_change_history_is_preserved_and_immutable(): void
    {
        $house = House::create(['code' => 'HOUSE-PC-1', 'name' => 'Plan Change House']);
        $oldPlan = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter']);
        $oldPrice = PlanPrice::factory()->create([
            'plan_id' => $oldPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $newPlan = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional']);
        $newPrice = PlanPrice::factory()->create([
            'plan_id' => $newPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $oldPlan->id,
            'plan_price_id' => $oldPrice->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Starter'],
            'price_snapshot' => ['total' => '1000.00'],
        ]));

        $change = $this->withHouseContext($house, fn (): SubscriptionPlanChange => SubscriptionPlanChange::create([
            'house_id' => (string) $house->getKey(),
            'subscription_id' => $subscription->id,
            'subscription_order_id' => null,
            'payment_id' => null,
            'change_type' => 'upgrade',
            'status' => 'pending_payment',
            'old_plan_id' => $oldPlan->id,
            'old_plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Starter'],
            'old_price_snapshot' => ['total' => '1000.00'],
            'new_plan_id' => $newPlan->id,
            'new_plan_snapshot' => ['id' => $newPlan->id, 'name' => 'Professional'],
            'new_price_snapshot' => ['total' => '1500.00'],
            'old_billing_cycle' => 'monthly',
            'new_billing_cycle' => 'monthly',
            'old_duration_days' => 30,
            'new_duration_days' => 30,
            'effective_date' => null,
            'credit_amount' => '333.33',
            'charge_amount' => '1166.67',
            'currency' => 'BDT',
        ]));

        $this->assertDatabaseHas('subscription_plan_changes', [
            'id' => $change->id,
            'house_id' => (string) $house->getKey(),
            'subscription_id' => $subscription->id,
            'change_type' => 'upgrade',
            'status' => 'pending_payment',
            'old_plan_id' => $oldPlan->id,
            'new_plan_id' => $newPlan->id,
            'credit_amount' => '333.33',
            'charge_amount' => '1166.67',
        ]);

        try {
            $this->withHouseContext($house, function () use ($change, $oldPlan): void {
                $change->new_plan_id = $oldPlan->id;
                $change->save();
            });
            $this->fail('Immutable plan-change fields must reject updates.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        try {
            $this->withHouseContext($house, fn () => $change->delete());
            $this->fail('Plan-change history must not be deleted.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
    }

    public function test_upgrade_preview_calculates_remaining_credit_and_limit_warnings(): void
    {
        $this->travelTo('2027-09-21 10:00:00');

        $house = House::create(['code' => 'HOUSE-PC-2', 'name' => 'Plan Change Pricing House']);
        $oldPlan = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter']);
        $oldPrice = PlanPrice::factory()->create([
            'plan_id' => $oldPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        PlanLimit::create(['plan_id' => $oldPlan->id, 'key' => 'projects', 'value' => 100]);

        $newPlan = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional']);
        PlanPrice::factory()->create([
            'plan_id' => $newPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        PlanLimit::create(['plan_id' => $newPlan->id, 'key' => 'projects', 'value' => 500]);

        $subscription = $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $oldPlan->id,
            'plan_price_id' => $oldPrice->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'plan_snapshot' => [
                'id' => $oldPlan->id,
                'name' => 'Starter',
                'features' => [],
                'limits' => ['projects' => 100],
            ],
            'price_snapshot' => [
                'plan_price_id' => $oldPrice->id,
                'billing_cycle' => 'monthly',
                'total' => '1000.00',
            ],
        ]));

        $preview = $this->withHouseContext(
            $house,
            fn (): array => app(PlanChangeService::class)->preview(
                $subscription,
                (string) $newPlan->getKey(),
                'monthly',
                null,
            ),
        );

        $this->assertSame('upgrade', $preview['change_type']);
        $this->assertSame('333.33', $preview['credit_amount']);
        $this->assertSame('1500.00', $preview['target']['subtotal']);
        $this->assertSame('1166.67', $preview['charge_amount']);
        $this->assertFalse($preview['usage_comparison_available']);
        $this->assertSame([], $preview['limit_warnings']);
    }

    public function test_approved_upgrade_applies_immediately_to_the_subscription(): void
    {
        $this->travelTo('2027-09-21 10:00:00');

        $house = House::create(['code' => 'HOUSE-PC-3', 'name' => 'Plan Change Approval House']);
        $oldPlan = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter']);
        $oldPrice = PlanPrice::factory()->create([
            'plan_id' => $oldPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $newPlan = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional']);
        $newPrice = PlanPrice::factory()->create([
            'plan_id' => $newPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $oldPlan->id,
            'plan_price_id' => $oldPrice->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Starter', 'features' => [], 'limits' => []],
            'price_snapshot' => ['total' => '1000.00'],
        ]));

        $change = $this->withHouseContext($house, fn (): SubscriptionPlanChange => SubscriptionPlanChange::create([
            'house_id' => (string) $house->getKey(),
            'subscription_id' => $subscription->id,
            'subscription_order_id' => null,
            'payment_id' => null,
            'change_type' => 'upgrade',
            'status' => 'pending_payment',
            'old_plan_id' => $oldPlan->id,
            'old_plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Starter'],
            'old_price_snapshot' => ['total' => '1000.00'],
            'new_plan_id' => $newPlan->id,
            'new_plan_snapshot' => ['id' => $newPlan->id, 'name' => 'Professional', 'features' => [], 'limits' => []],
            'new_price_snapshot' => ['plan_price_id' => $newPrice->id, 'billing_cycle' => 'monthly', 'total' => '1500.00'],
            'old_billing_cycle' => 'monthly',
            'new_billing_cycle' => 'monthly',
            'old_duration_days' => 30,
            'new_duration_days' => 30,
            'credit_amount' => '333.33',
            'charge_amount' => '1166.67',
            'currency' => 'BDT',
        ]));

        $order = $this->withHouseContext($house, fn (): SubscriptionOrder => SubscriptionOrder::factory()->create([
            'house_id' => (string) $house->getKey(),
            'plan_id' => $newPlan->id,
            'plan_price_id' => $newPrice->id,
            'status' => 'paid',
            'order_type' => 'plan_change',
            'plan_change_id' => $change->id,
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'plan_snapshot' => ['id' => $newPlan->id, 'name' => 'Professional', 'features' => [], 'limits' => []],
            'pricing_snapshot' => ['plan_price_id' => $newPrice->id, 'billing_cycle' => 'monthly', 'total' => '1500.00'],
        ]));

        $this->withHouseContext($house, function () use ($change, $order): void {
            $change->linkOrder((int) $order->getKey());
        });

        $updated = $this->withHouseContext(
            $house,
            fn (): Subscription => app(SubscriptionService::class)
                ->applyApprovedPlanChange($order, null, null),
        );

        $this->assertSame($newPlan->id, $updated->plan_id);
        $this->assertSame('2027-10-20', $updated->end_date?->format('Y-m-d'));
        $this->assertSame('active', $updated->status->value);
        $this->assertSame(
            'applied',
            $this->withHouseContext(
                $house,
                fn (): string => (string) SubscriptionPlanChange::query()->findOrFail($change->id)->status,
            ),
        );
    }

    public function test_scheduled_downgrade_applies_on_effective_date_once(): void
    {
        $house = House::create(['code' => 'HOUSE-PC-4', 'name' => 'Plan Change Schedule House']);
        $oldPlan = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional']);
        $oldPrice = PlanPrice::factory()->create([
            'plan_id' => $oldPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        $newPlan = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter']);
        $newPrice = PlanPrice::factory()->create([
            'plan_id' => $newPlan->id,
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $oldPlan->id,
            'plan_price_id' => $oldPrice->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Professional', 'features' => [], 'limits' => []],
            'price_snapshot' => ['plan_price_id' => $oldPrice->id, 'total' => '1500.00'],
        ]));

        $change = $this->withHouseContext($house, fn (): SubscriptionPlanChange => SubscriptionPlanChange::create([
            'house_id' => (string) $house->getKey(),
            'subscription_id' => $subscription->id,
            'subscription_order_id' => null,
            'payment_id' => null,
            'change_type' => 'downgrade',
            'status' => 'scheduled',
            'old_plan_id' => $oldPlan->id,
            'old_plan_snapshot' => ['id' => $oldPlan->id, 'name' => 'Professional'],
            'old_price_snapshot' => ['total' => '1500.00'],
            'new_plan_id' => $newPlan->id,
            'new_plan_snapshot' => ['id' => $newPlan->id, 'name' => 'Starter', 'features' => [], 'limits' => []],
            'new_price_snapshot' => ['plan_price_id' => $newPrice->id, 'billing_cycle' => 'monthly', 'total' => '1000.00'],
            'old_billing_cycle' => 'monthly',
            'new_billing_cycle' => 'monthly',
            'old_duration_days' => 30,
            'new_duration_days' => 30,
            'effective_date' => '2027-10-01',
            'credit_amount' => '0.00',
            'charge_amount' => '0.00',
            'currency' => 'BDT',
        ]));

        $this->travelTo('2027-10-01 10:00:00');

        $count = $this->withHouseContext(
            $house,
            fn (): int => app(PlanChangeService::class)->applyScheduledChanges(now()),
        );

        $this->assertSame(1, $count);

        $updated = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame($newPlan->id, $updated->plan_id);
        $this->assertSame('2027-10-30', $updated->end_date?->format('Y-m-d'));

        $this->withHouseContext($house, function (): void {
            app(PlanChangeService::class)->applyScheduledChanges(now());
        });

        $this->assertSame(
            'applied',
            $this->withHouseContext(
                $house,
                fn (): string => (string) SubscriptionPlanChange::query()->findOrFail($change->id)->status,
            ),
        );
    }

    /**
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withHouseContext(House $house, Closure $callback): mixed
    {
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
