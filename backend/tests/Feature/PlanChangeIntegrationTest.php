<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Services\PlanChangeService;
use App\Services\SubscriptionOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class PlanChangeIntegrationTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
    }

    public function test_upgrade_confirmation_uses_credit_coupon_payable_total_and_generates_consistent_invoice(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-1', 'Plan Change Integration House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-pci']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-pci']);
        PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);
        $method = $this->createPaymentMethod($superAdmin);
        $this->createCoupon($superAdmin, [
            'code' => 'PLAN10',
            'discount_type' => 'percentage',
            'discount_value' => '10',
        ]);

        $subscription = $this->createSubscription($house, $starter, $starterPrice, '1000.00');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/plan-change/preview", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
                'coupon_code' => 'PLAN10',
            ])
            ->assertOk()
            ->assertJsonPath('plan_change.credit_amount', '333.33')
            ->assertJsonPath('plan_change.charge_amount', '1016.67')
            ->assertJsonPath('plan_change.target.coupon_discount', '150.00');

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription_plan_change.upgrade_previewed',
            'user_id' => $admin->getKey(),
        ]);

        $confirm = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
                'coupon_code' => 'PLAN10',
                'reason' => 'Need more projects',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.status', 'pending_payment')
            ->assertJsonPath('plan_change.credit_amount', '333.33')
            ->assertJsonPath('plan_change.charge_amount', '1016.67')
            ->assertJsonPath('plan_change.reason', 'Need more projects')
            ->assertJsonPath('order.total', '1016.67')
            ->assertJsonPath('order.order_type', 'plan_change')
            ->assertJsonPath('order.subtotal', '1500.00')
            ->assertJsonPath('order.coupon_discount', '150.00');

        $changeId = (int) $confirm->json('plan_change.id');
        $orderId = (int) $confirm->json('order.id');

        $order = $this->withHouseContext(
            $house,
            fn (): SubscriptionOrder => SubscriptionOrder::query()->findOrFail($orderId),
        );

        $this->assertSame('1016.67', (string) $order->total_amount);
        $this->assertSame($changeId, (int) $order->plan_change_id);
        $this->assertSame('333.33', $order->pricing_snapshot['credit_amount']);
        $this->assertSame('1350.00', $order->pricing_snapshot['target_total']);
        $this->assertSame('1016.67', $order->pricing_snapshot['total']);

        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id'], [
            'amount' => '1016.67',
        ]);
        $this->approvePayment($superAdmin, $paymentId);

        $change = $this->withHouseContext(
            $house,
            fn (): SubscriptionPlanChange => SubscriptionPlanChange::query()->findOrFail($changeId),
        );
        $updated = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->getKey()),
        );

        $this->assertSame('applied', $change->status);
        $this->assertSame($paymentId, (int) $change->payment_id);
        $this->assertNotNull($change->approved_at);
        $this->assertSame($professional->getKey(), (int) $updated->plan_id);
        $this->assertSame(SubscriptionStatus::Active, $updated->status);
        $this->assertSame('2027-09-01', $updated->start_date?->format('Y-m-d'));
        $this->assertSame('2027-10-20', $updated->end_date?->format('Y-m-d'));

        $invoice = $this->withHouseContext(
            $house,
            fn (): Invoice => Invoice::query()->where('payment_id', $paymentId)->firstOrFail(),
        );

        $this->assertSame($subscription->getKey(), (int) $invoice->subscription_id);
        $this->assertSame('1500.00', (string) $invoice->subtotal);
        $this->assertSame('483.33', (string) $invoice->discount);
        $this->assertSame('1016.67', (string) $invoice->total);
        $this->assertSame('1016.67', (string) $invoice->paid_amount);

        foreach ([
            'subscription_plan_change.upgrade_created',
            'subscription_plan_change.approved',
            'subscription_plan_change.applied',
        ] as $event) {
            $this->assertDatabaseHas('activity_logs', [
                'event' => $event,
                'auditable_id' => $changeId,
            ]);
        }

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/billing-history')
            ->assertOk()
            ->assertJsonPath('plan_changes.0.id', $changeId)
            ->assertJsonPath('plan_changes.0.old_plan.name', 'Starter')
            ->assertJsonPath('plan_changes.0.new_plan.name', 'Professional')
            ->assertJsonPath('plan_changes.0.order_number', $order->order_number)
            ->assertJsonPath('plan_changes.0.reason', 'Need more projects');
    }

    public function test_cancelling_pending_upgrade_order_cancels_plan_change_and_expiry_syncs_the_same_way(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-2', 'Plan Change Cancel House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-cancel']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-cancel']);
        PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->createSubscription($house, $starter, $starterPrice, '1000.00');

        $first = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();

        $firstChangeId = (int) $first->json('plan_change.id');
        $firstOrderId = (int) $first->json('order.id');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$firstOrderId}/cancel")
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled');

        $this->withHouseContext($house, function () use ($firstChangeId): void {
            $change = SubscriptionPlanChange::query()->findOrFail($firstChangeId);

            $this->assertSame('cancelled', $change->status);
            $this->assertNotNull($change->cancelled_at);
        });

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription_plan_change.cancelled',
            'auditable_id' => $firstChangeId,
        ]);

        $second = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();

        $secondChangeId = (int) $second->json('plan_change.id');
        $secondOrderId = (int) $second->json('order.id');

        $this->travelTo(Carbon::parse('2027-09-23 10:00:00'));

        $this->withHouseContext($house, function () use ($secondChangeId, $secondOrderId, $house): void {
            $expired = app(SubscriptionOrderService::class)->expireOverdueOrders($house);

            $this->assertSame(1, $expired);
            $this->assertSame(
                'expired',
                (string) SubscriptionOrder::query()->findOrFail($secondOrderId)->status->value,
            );
            $this->assertSame(
                'cancelled',
                SubscriptionPlanChange::query()->findOrFail($secondChangeId)->status,
            );
        });

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.status', 'pending_payment');
    }

    public function test_payment_rejection_marks_change_rejected_keeps_order_policy_and_leaves_subscription_unchanged(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-3', 'Plan Change Rejection House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-reject']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-reject']);
        PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        $method = $this->createPaymentMethod($superAdmin);
        $subscription = $this->createSubscription($house, $starter, $starterPrice, '1000.00');

        $confirm = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();

        $changeId = (int) $confirm->json('plan_change.id');
        $orderId = (int) $confirm->json('order.id');
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id'], [
            'amount' => '1166.67',
        ]);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", [
                'rejection_reason' => 'Invalid transaction reference',
            ])
            ->assertOk()
            ->assertJsonPath('payment.status', 'rejected');

        $this->withHouseContext($house, function () use ($changeId, $orderId, $subscription, $starter): void {
            $change = SubscriptionPlanChange::query()->findOrFail($changeId);
            $order = SubscriptionOrder::query()->findOrFail($orderId);
            $current = Subscription::query()->findOrFail($subscription->getKey());

            $this->assertSame('rejected', $change->status);
            $this->assertSame('payment_submitted', $order->status->value);
            $this->assertSame($starter->getKey(), (int) $current->plan_id);
            $this->assertSame(SubscriptionStatus::Active, $current->status);
            $this->assertSame(0, Invoice::query()->count());
        });

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription_plan_change.rejected',
            'auditable_id' => $changeId,
        ]);

        // PRD-05 resubmission policy keeps the rejected order unresolved, so a new
        // plan change stays blocked until that policy changes.
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409);
    }

    public function test_scheduled_downgrade_payload_has_limit_warnings_and_applies_without_house_context_when_expired(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-4', 'Plan Change Downgrade House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-down']);
        $professionalPrice = PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        PlanLimit::create(['plan_id' => $professional->getKey(), 'key' => 'projects', 'value' => 100]);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-down']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        PlanLimit::create(['plan_id' => $starter->getKey(), 'key' => 'projects', 'value' => 50]);

        $subscription = $this->createSubscription(
            $house,
            $professional,
            $professionalPrice,
            '1500.00',
            ['projects' => 100],
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/plan-change/preview", [
                'plan_id' => $starter->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('plan_change.change_type', 'downgrade')
            ->assertJsonPath('plan_change.effective_date', '2027-10-01')
            ->assertJsonPath('plan_change.usage_comparison_available', false)
            ->assertJsonPath('plan_change.limit_warnings.0.key', 'projects')
            ->assertJsonPath('plan_change.limit_warnings.0.current_limit', 100)
            ->assertJsonPath('plan_change.limit_warnings.0.target_limit', 50);

        $confirm = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/downgrade/confirm", [
                'plan_id' => $starter->getKey(),
                'billing_cycle' => 'monthly',
                'reason' => 'Downsizing next cycle',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.status', 'scheduled')
            ->assertJsonPath('plan_change.effective_date', '2027-10-01')
            ->assertJsonPath('plan_change.reason', 'Downsizing next cycle')
            ->assertJsonPath('plan_change.limit_warnings.0.key', 'projects')
            ->assertJsonPath('preview.limit_warnings.0.target_limit', 50);

        $changeId = (int) $confirm->json('plan_change.id');

        $this->travelTo(Carbon::parse('2027-10-01 00:00:01'));

        $this->artisan('subscriptions:expire')
            ->assertSuccessful()
            ->expectsOutput('Expired 1 subscription(s).');

        $this->withHouseContext($house, function () use ($subscription): void {
            $this->assertSame(
                SubscriptionStatus::Expired,
                Subscription::query()->findOrFail($subscription->getKey())->status,
            );
        });

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $applied = app(PlanChangeService::class)->applyScheduledChanges(now());
        $this->assertSame(1, $applied);

        $this->withHouseContext($house, function () use ($subscription, $starter, $changeId): void {
            $updated = Subscription::query()->findOrFail($subscription->getKey());
            $change = SubscriptionPlanChange::query()->findOrFail($changeId);

            $this->assertSame($starter->getKey(), (int) $updated->plan_id);
            $this->assertSame(SubscriptionStatus::Active, $updated->status);
            $this->assertSame('2027-10-01', $updated->start_date?->format('Y-m-d'));
            $this->assertSame('2027-10-30', $updated->end_date?->format('Y-m-d'));
            $this->assertSame('applied', $change->status);
        });

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription_plan_change.scheduled',
            'auditable_id' => $changeId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription_plan_change.applied',
            'auditable_id' => $changeId,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes")
            ->assertOk()
            ->assertJsonPath('plan_changes.0.id', $changeId)
            ->assertJsonPath('plan_changes.0.limit_warnings.0.key', 'projects')
            ->assertJsonPath('plan_changes.0.usage_comparison_available', false);
    }

    public function test_cancelling_scheduled_downgrade_records_reason_and_keeps_subscription_unchanged(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-5', 'Plan Change Downgrade Cancel House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-dcancel']);
        $professionalPrice = PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-dcancel']);
        PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->createSubscription($house, $professional, $professionalPrice, '1500.00');

        $confirm = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/downgrade/confirm", [
                'plan_id' => $starter->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();

        $changeId = (int) $confirm->json('plan_change.id');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/plan-changes/{$changeId}/cancel", [
                'reason' => 'Changed mind',
            ])
            ->assertOk()
            ->assertJsonPath('plan_change.status', 'cancelled');

        $this->withHouseContext($house, function () use ($subscription, $professional, $changeId): void {
            $current = Subscription::query()->findOrFail($subscription->getKey());
            $change = SubscriptionPlanChange::query()->findOrFail($changeId);

            $this->assertSame($professional->getKey(), (int) $current->plan_id);
            $this->assertSame('cancelled', $change->status);
        });

        $log = ActivityLog::query()
            ->where('event', 'subscription_plan_change.cancelled')
            ->where('auditable_id', $changeId)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('Changed mind', $log->new_values['cancellation_reason']);

        // A cancelled downgrade must never be applied by the scheduler.
        $this->travelTo(Carbon::parse('2027-10-01 00:00:01'));
        $this->assertSame(0, app(PlanChangeService::class)->applyScheduledChanges(now()));

        $this->withHouseContext($house, function () use ($subscription, $professional): void {
            $current = Subscription::query()->findOrFail($subscription->getKey());
            $this->assertSame($professional->getKey(), (int) $current->plan_id);
            $this->assertSame(SubscriptionStatus::Active, $current->status);
        });

        // Once the effective date arrives, a new scheduled downgrade cannot be
        // cancelled and is applied exactly once by the scheduler.
        $confirmAgain = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/downgrade/confirm", [
                'plan_id' => $starter->getKey(),
                'billing_cycle' => 'monthly',
                'reason' => 'Downsize now',
            ])
            ->assertCreated()
            ->assertJsonPath('plan_change.effective_date', '2027-10-01');

        $secondChangeId = (int) $confirmAgain->json('plan_change.id');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/plan-changes/{$secondChangeId}/cancel")
            ->assertStatus(409);

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->assertSame(1, app(PlanChangeService::class)->applyScheduledChanges(now()));
        $this->assertSame(0, app(PlanChangeService::class)->applyScheduledChanges(now()));

        $this->withHouseContext($house, function () use ($subscription, $starter, $secondChangeId): void {
            $current = Subscription::query()->findOrFail($subscription->getKey());
            $change = SubscriptionPlanChange::query()->findOrFail($secondChangeId);

            $this->assertSame($starter->getKey(), (int) $current->plan_id);
            $this->assertSame('2027-10-01', $current->start_date?->format('Y-m-d'));
            $this->assertSame('2027-10-30', $current->end_date?->format('Y-m-d'));
            $this->assertSame('applied', $change->status);
        });
    }

    public function test_plan_change_routes_enforce_super_admin_permission_tenant_isolation_and_pagination_caps(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $houseA = $this->house('HOUSE-PCI-6A', 'Plan Change Isolation A');
        $houseB = $this->house('HOUSE-PCI-6B', 'Plan Change Isolation B');
        $adminA = $this->member();
        $adminB = $this->member();
        $plainMember = $this->member();
        $this->attachHouseAdmin($superAdmin, $houseA, $adminA);
        $this->attachHouseAdmin($superAdmin, $houseB, $adminB);
        $this->attachMember($superAdmin, $houseA, $plainMember);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-iso']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-iso']);
        PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->createSubscription($houseA, $starter, $starterPrice, '1000.00');
        $confirmed = $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();
        $changeId = (int) $confirmed->json('plan_change.id');

        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/upgrade/confirm", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/plan-changes/{$changeId}/cancel")
            ->assertNotFound();

        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes")
            ->assertForbidden();
        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->getKey()}/plan-change/preview", [
                'plan_id' => $professional->getKey(),
                'billing_cycle' => 'monthly',
            ])
            ->assertForbidden();

        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes?per_page=101")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->getKey()}/plan-changes?per_page=1")
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('plan_changes.0.id', $changeId);
    }

    public function test_second_upgrade_uses_current_cycle_total_not_credit_adjusted_paid_amount(): void
    {
        $this->travelTo(Carbon::parse('2027-09-21 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PCI-7', 'Plan Change Repeat Upgrade House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $starter = Plan::factory()->create(['display_order' => 1, 'name' => 'Starter', 'slug' => 'starter-repeat']);
        $starterPrice = PlanPrice::factory()->create([
            'plan_id' => $starter->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);
        $professional = Plan::factory()->create(['display_order' => 2, 'name' => 'Professional', 'slug' => 'professional-repeat']);
        $professionalPrice = PlanPrice::factory()->create([
            'plan_id' => $professional->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1500.00',
            'duration_days' => 30,
        ]);
        $business = Plan::factory()->create(['display_order' => 3, 'name' => 'Business', 'slug' => 'business-repeat']);
        PlanPrice::factory()->create([
            'plan_id' => $business->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '2000.00',
            'duration_days' => 30,
        ]);

        $subscription = $this->createSubscription($house, $starter, $starterPrice, '1000.00');

        $upgraded = $this->withHouseContext($house, function () use ($subscription, $professional, $professionalPrice): Subscription {
            $change = SubscriptionPlanChange::create([
                'house_id' => (string) tenant()->getKey(),
                'subscription_id' => $subscription->getKey(),
                'subscription_order_id' => null,
                'payment_id' => null,
                'change_type' => 'upgrade',
                'status' => 'pending_payment',
                'old_plan_id' => $subscription->plan_id,
                'old_plan_snapshot' => $subscription->plan_snapshot,
                'old_price_snapshot' => $subscription->price_snapshot,
                'new_plan_id' => $professional->getKey(),
                'new_plan_snapshot' => ['id' => $professional->getKey(), 'name' => $professional->name, 'features' => [], 'limits' => []],
                'new_price_snapshot' => [
                    'plan_price_id' => $professionalPrice->getKey(),
                    'billing_cycle' => 'monthly',
                    'subtotal' => '1500.00',
                    'total' => '1500.00',
                ],
                'old_billing_cycle' => 'monthly',
                'new_billing_cycle' => 'monthly',
                'old_duration_days' => 30,
                'new_duration_days' => 30,
                'credit_amount' => '333.33',
                'charge_amount' => '1166.67',
                'currency' => 'BDT',
            ]);

            $updated = Subscription::query()->findOrFail($subscription->getKey());
            $updated->applyPlanChange(
                $professional->getKey(),
                $professionalPrice->getKey(),
                'monthly',
                30,
                ['id' => $professional->getKey(), 'name' => $professional->name, 'features' => [], 'limits' => []],
                array_merge($change->new_price_snapshot, ['paid_amount' => '1166.67']),
            );

            return $updated->refresh();
        });

        $preview = $this->withHouseContext(
            $house,
            fn (): array => app(PlanChangeService::class)->preview(
                $upgraded,
                (string) $business->getKey(),
                'monthly',
                null,
            ),
        );

        $this->assertSame('1500.00', $preview['credit_amount']);
        $this->assertSame('500.00', $preview['charge_amount']);
    }

    /**
     * @param  array<string, int|null>  $limits
     */
    private function createSubscription(
        House $house,
        Plan $plan,
        PlanPrice $price,
        string $total,
        array $limits = [],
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
                'limits' => $limits === [] ? (object) [] : $limits,
            ],
            'price_snapshot' => [
                'plan_price_id' => $price->getKey(),
                'billing_cycle' => 'monthly',
                'plan_price' => $price->price,
                'plan_discount' => $price->discount,
                'subtotal' => $total,
                'total' => $total,
                'paid_amount' => $total,
            ],
        ]));
    }
}
