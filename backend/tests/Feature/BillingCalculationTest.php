<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Models\House;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class BillingCalculationTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
    }

    public function test_price_discount_billing_cycle_and_coupon_totals_use_decimal_math(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CALC-1', 'Calculation House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $plan = $this->createBillingPlan($superAdmin, [
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1000.00',
                    'discount' => '100.00',
                    'duration_days' => 30,
                ],
                [
                    'billing_cycle' => 'quarterly',
                    'price' => '2700.00',
                    'discount' => '250.00',
                    'duration_days' => 90,
                ],
                [
                    'billing_cycle' => 'yearly',
                    'price' => '10000.00',
                    'discount' => '0.00',
                    'duration_days' => 365,
                ],
            ],
        ]);

        $this->createCoupon($superAdmin, [
            'code' => 'DECIMAL125',
            'discount_type' => 'percentage',
            'discount_value' => '12.5',
        ]);
        $this->createCoupon($superAdmin, [
            'code' => 'CAP100',
            'discount_type' => 'percentage',
            'discount_value' => '25',
            'max_discount_amount' => '100',
        ]);

        $preview = fn (string $cycle, ?string $coupon = null): TestResponse => $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => $cycle,
                'coupon_code' => $coupon,
                'plan_price' => '1.00',
                'total' => '1.00',
            ]);

        $preview('monthly', 'decimal125')
            ->assertOk()
            ->assertJsonPath('checkout.plan_price', '1000.00')
            ->assertJsonPath('checkout.plan_discount', '100.00')
            ->assertJsonPath('checkout.subtotal', '900.00')
            ->assertJsonPath('checkout.coupon_discount', '112.50')
            ->assertJsonPath('checkout.total_discount', '212.50')
            ->assertJsonPath('checkout.tax_amount', '0.00')
            ->assertJsonPath('checkout.total', '787.50')
            ->assertJsonPath('checkout.duration_days', 30)
            ->assertJsonPath('checkout.currency', 'BDT');

        $preview('monthly', 'cap100')
            ->assertOk()
            ->assertJsonPath('checkout.subtotal', '900.00')
            ->assertJsonPath('checkout.coupon_discount', '100.00')
            ->assertJsonPath('checkout.total_discount', '200.00')
            ->assertJsonPath('checkout.total', '800.00');

        $preview('quarterly')
            ->assertOk()
            ->assertJsonPath('checkout.billing_cycle', 'quarterly')
            ->assertJsonPath('checkout.duration_days', 90)
            ->assertJsonPath('checkout.plan_price', '2700.00')
            ->assertJsonPath('checkout.plan_discount', '250.00')
            ->assertJsonPath('checkout.subtotal', '2450.00')
            ->assertJsonPath('checkout.total', '2450.00')
            ->assertJsonPath('checkout.coupon', null);

        $preview('yearly')
            ->assertOk()
            ->assertJsonPath('checkout.billing_cycle', 'yearly')
            ->assertJsonPath('checkout.duration_days', 365)
            ->assertJsonPath('checkout.plan_price', '10000.00')
            ->assertJsonPath('checkout.total', '10000.00');

        $preview('weekly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['billing_cycle']);

        $this->assertDatabaseCount('subscription_orders', 0);
    }

    public function test_subscription_dates_are_inclusive_and_expire_the_day_after_end_date(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CALC-2', 'Expiry House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $subscription = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );

        $this->assertSame('2027-09-01', $subscription->start_date?->format('Y-m-d'));
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame(30, $subscription->remainingDays());
        $this->assertTrue($subscription->hasAccess());

        $this->travelTo(Carbon::parse('2027-09-30 23:59:00'));

        $this->artisan('subscriptions:expire')
            ->assertSuccessful()
            ->expectsOutput('Expired 0 subscription(s).');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.end_date', '2027-09-30')
            ->assertJsonPath('subscription.remaining_days', 1)
            ->assertJsonPath('subscription.is_active', true);

        $this->travelTo(Carbon::parse('2027-10-01 00:00:01'));

        $this->artisan('subscriptions:expire')
            ->assertSuccessful()
            ->expectsOutput('Expired 1 subscription(s).');

        $expired = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );
        $this->assertSame(SubscriptionStatus::Expired, $expired->status);
        $this->assertSame(0, $expired->remainingDays());
        $this->assertFalse($expired->hasAccess());
    }

    public function test_renewal_period_boundaries_extend_active_and_restart_expired_subscriptions(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CALC-3', 'Renewal Calculation House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $subscriptionId = (int) $this->withHouseContext(
            $house,
            fn (): int => (int) Subscription::query()->value('id'),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionId}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('renewal.mode', 'extension')
            ->assertJsonPath('renewal.current_end_date', '2027-09-30')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-01')
            ->assertJsonPath('renewal.estimated_end_date', '2027-10-30')
            ->assertJsonPath('renewal.starts_on_approval', false);

        $this->travelTo(Carbon::parse('2027-10-05 09:00:00'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionId}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('renewal.mode', 'restart')
            ->assertJsonPath('renewal.current_status', 'expired')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-05')
            ->assertJsonPath('renewal.estimated_end_date', '2027-11-03')
            ->assertJsonPath('renewal.starts_on_approval', true);
    }

    public function test_plan_change_http_endpoints_confirm_upgrade_index_and_cancel_downgrade(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-http']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-http']);
        $professionalPrice = PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);

        $upgradeHouse = $this->house('HOUSE-CALC-5', 'Plan Change HTTP House');
        $upgradeAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $upgradeHouse, $upgradeAdmin);
        $subscription = $this->createDirectSubscription($upgradeHouse, $starter, $starterPrice, '1000.00');

        $this->actingAs($upgradeAdmin)
            ->withSession(['active_house_id' => $upgradeHouse->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes")
            ->assertOk()
            ->assertJsonCount(0, 'plan_changes');

        $upgrade = $this->actingAs($upgradeAdmin)
            ->withSession(['active_house_id' => $upgradeHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.change_type', 'upgrade')
            ->assertJsonPath('plan_change.status', 'pending_payment')
            ->assertJsonPath('plan_change.credit_amount', '333.33')
            ->assertJsonPath('plan_change.charge_amount', '1166.67')
            ->assertJsonPath('order.order_type', 'plan_change');

        $changeId = (int) $upgrade->json('plan_change.id');

        $this->actingAs($upgradeAdmin)
            ->withSession(['active_house_id' => $upgradeHouse->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes")
            ->assertOk()
            ->assertJsonCount(1, 'plan_changes')
            ->assertJsonPath('plan_changes.0.id', $changeId);

        $this->actingAs($upgradeAdmin)
            ->withSession(['active_house_id' => $upgradeHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409);

        $downgradeHouse = $this->house('HOUSE-CALC-6', 'Downgrade HTTP House');
        $downgradeAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $downgradeHouse, $downgradeAdmin);
        $downgradeSubscription = $this->createDirectSubscription(
            $downgradeHouse,
            $professional,
            $professionalPrice,
            '1500.00',
        );

        $downgrade = $this->actingAs($downgradeAdmin)
            ->withSession(['active_house_id' => $downgradeHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$downgradeSubscription->getKey()}/downgrade/confirm", [
                'plan_id' => $starter->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.change_type', 'downgrade')
            ->assertJsonPath('plan_change.status', 'scheduled');

        $downgradeChangeId = (int) $downgrade->json('plan_change.id');

        $this->actingAs($downgradeAdmin)
            ->withSession(['active_house_id' => $downgradeHouse->getKey()])
            ->postJson("/api/house/plan-changes/{$downgradeChangeId}/cancel")
            ->assertOk()
            ->assertJsonPath('plan_change.status', 'cancelled');
    }

    private function createDirectSubscription(
        House $house,
        Plan $plan,
        PlanPrice $price,
        string $total,
    ): Subscription {
        return $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $plan->getKey(),
            'plan_price_id' => $price->getKey(),
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'activated_at' => now(),
            'plan_snapshot' => [
                'id' => $plan->getKey(),
                'name' => $plan->name,
                'slug' => $plan->slug,
                'features' => [],
                'limits' => [],
            ],
            'price_snapshot' => ['total' => $total, 'paid_amount' => $total],
        ]));
    }

    public function test_upgrade_preview_prorates_remaining_credit_on_first_and_last_day(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CALC-4', 'Upgrade Calculation House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional']);
        PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $starter->getKey(),
            'plan_price_id' => $starterPrice->getKey(),
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'activated_at' => now(),
            'plan_snapshot' => ['id' => $starter->getKey(), 'name' => 'Starter', 'slug' => 'starter'],
            'price_snapshot' => ['total' => '1000.00', 'paid_amount' => '1000.00'],
        ]));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/plan-change/preview", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('plan_change.change_type', 'upgrade')
            ->assertJsonPath('plan_change.credit_amount', '1000.00')
            ->assertJsonPath('plan_change.charge_amount', '500.00')
            ->assertJsonPath('plan_change.target.total', '1500.00');

        $this->travelTo(Carbon::parse('2027-09-30 10:00:00'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/plan-change/preview", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('plan_change.credit_amount', '33.33')
            ->assertJsonPath('plan_change.charge_amount', '1466.67');

        $this->assertSame(1, DB::table('subscriptions')->where('house_id', $house->getKey())->count());
    }
}
