<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Exceptions\SubscriptionException;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SubscriptionActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        config([
            'filesystems.payment_logo_disk' => 'public',
            'billing.payment_proof_disk' => 'local',
            'billing.payment_screenshot_required' => true,
            'billing.payment_proof_max_size_kb' => 5120,
            'billing.payment_method_logo_max_size_kb' => 2048,
        ]);
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    public function test_approved_payment_activates_subscription_with_dates_snapshot_and_idempotency(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SUB-1', 'Subscription House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $orderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $orderNumber = (string) SubscriptionOrder::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($orderId)
            ->value('order_number');
        $planPriceId = (int) DB::table('plan_prices')
            ->where('plan_id', $planData['plan']['id'])
            ->value('id');

        $this->assertDatabaseCount('subscriptions', 0);

        $this->approvePayment($superAdmin, $paymentId);

        $subscription = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );

        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame((string) $house->getKey(), (string) $subscription->house_id);
        $this->assertSame($orderId, $subscription->subscription_order_id);
        $this->assertSame($planData['plan']['id'], $subscription->plan_id);
        $this->assertSame($planPriceId, $subscription->plan_price_id);
        $this->assertSame('monthly', $subscription->billing_cycle);
        $this->assertSame(30, $subscription->duration_days);
        $this->assertSame('BDT', $subscription->currency);
        $this->assertSame('2027-09-01', $subscription->start_date?->format('Y-m-d'));
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertNotNull($subscription->activated_at);
        $this->assertNull($subscription->cancelled_at);
        $this->assertTrue($subscription->hasAccess());
        $this->assertSame(30, $subscription->remainingDays());
        $this->assertSame('Professional Plan', $subscription->plan_snapshot['name']);
        $this->assertSame(
            ['employee-management', 'reports'],
            collect($subscription->features())->pluck('slug')->sort()->values()->all(),
        );
        $this->assertSame(100, $subscription->limits()['max_employees']);
        $this->assertSame('1000.00', $subscription->price_snapshot['total']);
        $this->assertSame('BDT', $subscription->price_snapshot['currency']);
        $this->assertSame($orderNumber, $subscription->price_snapshot['order_number']);
        $this->assertSame($paymentId, (int) $subscription->price_snapshot['payment_id']);

        $activatedLog = ActivityLog::query()
            ->where('event', 'subscription.activated')
            ->where('auditable_type', Subscription::class)
            ->where('auditable_id', $subscription->id)
            ->firstOrFail();
        $this->assertSame($superAdmin->id, $activatedLog->user_id);
        $this->assertNull($activatedLog->old_values);
        $this->assertSame('active', $activatedLog->new_values['status']);
        $this->assertSame('2027-09-01', $activatedLog->new_values['start_date']);
        $this->assertSame('2027-09-30', $activatedLog->new_values['end_date']);
        $this->assertSame((string) $house->getKey(), $activatedLog->new_values['house_id']);
        $this->assertSame($orderNumber, $activatedLog->new_values['order_number']);

        $order = $this->withHouseContext(
            $house,
            fn (): SubscriptionOrder => SubscriptionOrder::query()->findOrFail($orderId),
        );
        $again = app(SubscriptionService::class)->activateFromPaidOrder($order, null, $superAdmin);

        $this->assertSame($subscription->id, $again->id);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('event', 'subscription.activated')
                ->where('auditable_id', $subscription->id)
                ->count(),
        );

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409);
        $this->assertDatabaseCount('subscriptions', 1);

        $secondOrderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $secondPaymentId = $this->submitPayment($admin, $house, $secondOrderId, $method['id']);
        $this->approvePayment($superAdmin, $secondPaymentId);

        $this->assertDatabaseCount('subscriptions', 2);

        $oldSubscription = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $newSubscription = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()
                ->where('subscription_order_id', $secondOrderId)
                ->firstOrFail(),
        );

        $this->assertSame(SubscriptionStatus::Cancelled, $oldSubscription->status);
        $this->assertNotNull($oldSubscription->cancelled_at);
        $this->assertSame(SubscriptionStatus::Active, $newSubscription->status);
        $this->assertSame('2027-09-01', $newSubscription->start_date?->format('Y-m-d'));
        $this->assertSame('2027-09-30', $newSubscription->end_date?->format('Y-m-d'));
        $this->assertSame(
            1,
            DB::table('subscriptions')
                ->where('house_id', $house->getKey())
                ->where('status', 'active')
                ->count(),
        );

        $cancelledLog = ActivityLog::query()
            ->where('event', 'subscription.cancelled')
            ->where('auditable_type', Subscription::class)
            ->where('auditable_id', $subscription->id)
            ->firstOrFail();
        $this->assertSame($superAdmin->id, $cancelledLog->user_id);
        $this->assertSame('active', $cancelledLog->old_values['status']);
        $this->assertSame('cancelled', $cancelledLog->new_values['status']);
        $this->assertSame('Superseded by a new subscription', $cancelledLog->new_values['reason']);
        $this->assertSame($secondOrderId, $cancelledLog->new_values['superseded_by_order_id']);
        $this->assertSame(2, ActivityLog::query()->where('event', 'subscription.activated')->count());
    }

    public function test_house_subscription_dashboard_feature_access_and_cross_house_isolation(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $this->getJson('/api/house/subscription')->assertUnauthorized();
        $this->getJson('/api/house/features')->assertUnauthorized();
        $this->getJson('/api/house/features/reports')->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SUB-2', 'Dashboard House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plainMember = $this->member();
        $this->attachMember($superAdmin, $house, $plainMember);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertForbidden();
        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertForbidden();
        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription', null);
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');

        $orderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.plan.id', $planData['plan']['id'])
            ->assertJsonPath('subscription.plan.name', 'Professional Plan')
            ->assertJsonPath('subscription.plan.slug', 'professional-plan')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.status_label', 'Active')
            ->assertJsonPath('subscription.start_date', '2027-09-01')
            ->assertJsonPath('subscription.end_date', '2027-09-30')
            ->assertJsonPath('subscription.remaining_days', 30)
            ->assertJsonPath('subscription.is_active', true)
            ->assertJsonPath('subscription.billing_cycle', 'monthly')
            ->assertJsonPath('subscription.duration_days', 30)
            ->assertJsonPath('subscription.currency', 'BDT')
            ->assertJsonPath('subscription.limits.max_employees', 100)
            ->assertJsonPath('subscription.price_snapshot.total', '1000.00');

        $this->assertSame(
            ['employee-management', 'reports'],
            collect($response->json('subscription.features'))->pluck('slug')->sort()->values()->all(),
        );
        $this->assertSame(
            ['employee-management', 'reports'],
            collect($response->json('subscription.plan_features'))->pluck('slug')->sort()->values()->all(),
        );

        $featuresResponse = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features')
            ->assertOk();
        $this->assertSame(
            ['employee-management', 'reports'],
            collect($featuresResponse->json('features'))->pluck('slug')->sort()->values()->all(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertOk()
            ->assertJsonPath('feature.slug', 'reports')
            ->assertJsonPath('feature.allowed', true)
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.remaining_days', 30)
            ->assertJsonPath('subscription.plan.slug', 'professional-plan');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/live-location')
            ->assertForbidden()
            ->assertJsonPath('code', 'feature_unavailable')
            ->assertJsonPath('message', 'Your current plan does not include the live-location feature.');

        $secondHouse = $this->house('HOUSE-SUB-3', 'Other Subscription House');
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription', null);
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');
        $this->assertSame(
            0,
            $this->withHouseContext(
                $secondHouse,
                fn (): int => Subscription::query()->count(),
            ),
        );
    }

    public function test_expired_subscription_blocks_feature_apis_but_billing_stays_available(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $this->getJson('/api/house/subscription')->assertUnauthorized();
        $this->getJson('/api/house/features/reports')->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SUB-4', 'Expired Subscription House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $this->travelTo(Carbon::parse('2027-09-30 23:00:00'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.is_active', true)
            ->assertJsonPath('subscription.remaining_days', 1);
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertOk();

        $this->travelTo(Carbon::parse('2027-10-01 00:05:00'));

        $dashboard = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.status', 'expired')
            ->assertJsonPath('subscription.status_label', 'Expired')
            ->assertJsonPath('subscription.is_active', false)
            ->assertJsonPath('subscription.remaining_days', 0)
            ->assertJsonCount(0, 'subscription.features');

        $this->assertSame(
            ['employee-management', 'reports'],
            collect($dashboard->json('subscription.plan_features'))->pluck('slug')->sort()->values()->all(),
        );
        $this->assertDatabaseHas('subscriptions', [
            'house_id' => $house->getKey(),
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'subscription.expired',
            'auditable_type' => Subscription::class,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive')
            ->assertJsonPath('message', 'Your subscription is not active. Please renew your plan.');
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');

        foreach ([
            '/api/house/plans',
            '/api/house/orders',
            '/api/house/payments',
            '/api/house/payment-methods',
            '/api/house/subscription',
        ] as $billingUrl) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->getJson($billingUrl)
                ->assertOk();
        }
    }

    public function test_subscriptions_expire_command_expires_overdue_across_houses(): void
    {
        $this->travelTo(Carbon::parse('2027-11-01 09:00:00'));

        $superAdmin = $this->superAdmin();
        $planData = $this->createPlanWithFeatures($superAdmin);
        $planId = (int) $planData['plan']['id'];
        $priceId = (int) DB::table('plan_prices')->where('plan_id', $planId)->value('id');

        $houseOne = $this->house('HOUSE-SUB-5', 'Overdue House One');
        $houseTwo = $this->house('HOUSE-SUB-6', 'Overdue House Two');
        $houseThree = $this->house('HOUSE-SUB-7', 'Fresh House');

        $first = $this->createSubscriptionDirect($houseOne, $planId, $priceId, [
            'start_date' => '2027-10-01',
            'end_date' => '2027-10-31',
        ]);
        $second = $this->createSubscriptionDirect($houseTwo, $planId, $priceId, [
            'start_date' => '2027-10-10',
            'end_date' => '2027-10-31',
        ]);
        $fresh = $this->createSubscriptionDirect($houseThree, $planId, $priceId, [
            'start_date' => '2027-11-01',
            'end_date' => '2027-11-30',
        ]);

        $this->artisan('subscriptions:expire')
            ->assertSuccessful()
            ->expectsOutput('Expired 2 subscription(s).');

        $this->assertDatabaseHas('subscriptions', ['id' => $first->id, 'status' => 'expired']);
        $this->assertDatabaseHas('subscriptions', ['id' => $second->id, 'status' => 'expired']);
        $this->assertDatabaseHas('subscriptions', ['id' => $fresh->id, 'status' => 'active']);

        $expiredLogs = ActivityLog::query()
            ->where('event', 'subscription.expired')
            ->where('auditable_type', Subscription::class)
            ->get();
        $this->assertCount(2, $expiredLogs);
        $this->assertTrue($expiredLogs->every(fn (ActivityLog $log): bool => $log->user_id === null));
        $this->assertSame('active', $expiredLogs->first()->old_values['status']);
        $this->assertSame('expired', $expiredLogs->first()->new_values['status']);

        $freshModel = $this->withHouseContext(
            $houseThree,
            fn (): Subscription => Subscription::query()->findOrFail($fresh->id),
        );
        $this->assertTrue($freshModel->hasAccess());
    }

    public function test_subscription_status_transitions_and_immutability(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $planData = $this->createPlanWithFeatures($superAdmin);
        $planId = (int) $planData['plan']['id'];
        $priceId = (int) DB::table('plan_prices')->where('plan_id', $planId)->value('id');
        $house = $this->house('HOUSE-SUB-8', 'Status House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $pending = $this->createSubscriptionDirect($house, $planId, $priceId, [
            'status' => SubscriptionStatus::Pending,
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'activated_at' => null,
        ]);
        $this->assertFalse($pending->hasAccess());
        $this->assertFalse($pending->statusEnum()->grantsAccess());

        $service = app(SubscriptionService::class);
        $active = $service->transition($pending, SubscriptionStatus::Active, $superAdmin);
        $this->assertSame(SubscriptionStatus::Active, $active->status);
        $this->assertTrue($active->hasAccess());
        $this->assertSame(
            'subscription.activated',
            ActivityLog::query()
                ->where('auditable_type', Subscription::class)
                ->where('auditable_id', $pending->id)
                ->orderByDesc('id')
                ->value('event'),
        );

        $suspended = $service->transition($active, SubscriptionStatus::Suspended, $superAdmin);
        $this->assertSame(SubscriptionStatus::Suspended, $suspended->status);
        $this->assertFalse($suspended->hasAccess());
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription.suspended',
            'auditable_id' => $pending->id,
        ]);
        $suspendedNotification = $admin->notifications()->get()->first(
            fn ($notification): bool => ($notification->data['type'] ?? null) === 'subscription.suspended',
        );
        $this->assertNotNull($suspendedNotification);
        $this->assertSame($pending->id, (int) $suspendedNotification->data['subscription_id']);

        $reactivated = $service->transition($suspended, SubscriptionStatus::Active, $superAdmin);
        $this->assertSame(SubscriptionStatus::Active, $reactivated->status);

        try {
            $service->transition($reactivated, SubscriptionStatus::Pending, $superAdmin);
            $this->fail('Active subscriptions must not transition back to pending.');
        } catch (SubscriptionException $exception) {
            $this->assertSame(
                'Subscription status cannot transition from active to pending.',
                $exception->getMessage(),
            );
        }

        $this->withHouseContext($house, function () use ($pending): void {
            $subscription = Subscription::query()->findOrFail($pending->id);

            $subscription->start_date = '2027-01-01';

            try {
                $subscription->save();
                $this->fail('Subscription dates must be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $subscription->refresh();
            $subscription->plan_snapshot = ['tampered' => true];

            try {
                $subscription->save();
                $this->fail('Subscription snapshots must be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $subscription->refresh();
            $subscription->status = SubscriptionStatus::Pending;

            try {
                $subscription->save();
                $this->fail('Invalid status transitions must be rejected by the model.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot transition', $exception->getMessage());
            }

            $subscription->refresh();

            try {
                $subscription->delete();
                $this->fail('Subscriptions must never be deletable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
            }
        });

        $cancelled = $service->transition($reactivated, SubscriptionStatus::Cancelled, $superAdmin);
        $this->assertSame(SubscriptionStatus::Cancelled, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'subscription.cancelled',
            'auditable_id' => $pending->id,
        ]);

        try {
            $service->transition($cancelled, SubscriptionStatus::Active, $superAdmin);
            $this->fail('Cancelled subscriptions must be terminal.');
        } catch (SubscriptionException $exception) {
            $this->assertSame(
                'Subscription status cannot transition from cancelled to active.',
                $exception->getMessage(),
            );
        }

        $this->withHouseContext($house, function () use ($pending): void {
            $subscription = Subscription::query()->findOrFail($pending->id);

            try {
                $subscription->status = SubscriptionStatus::Active;
                $subscription->save();
                $this->fail('Terminal subscriptions must not be modified.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be modified', $exception->getMessage());
            }

            $subscription->refresh();

            try {
                $subscription->delete();
                $this->fail('Terminal subscriptions must never be deletable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
            }
        });

        $this->assertTrue(SubscriptionStatus::Trialing->grantsAccess());
        $this->assertFalse(SubscriptionStatus::Expired->grantsAccess());
        $this->assertTrue(SubscriptionStatus::Expired->isTerminal());
    }

    public function test_subscription_snapshot_stays_frozen_when_current_plan_changes(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SUB-9', 'Frozen Snapshot House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $planId = (int) $planData['plan']['id'];
        $reportsFeatureId = (int) DB::table('features')->where('slug', 'reports')->value('id');

        // Simulate later plan changes outside the subscription snapshot.
        DB::table('plans')->where('id', $planId)->update(['name' => 'Changed Plan']);
        DB::table('feature_plan')->where('plan_id', $planId)->delete();
        DB::table('feature_plan')->insert([
            'feature_id' => $reportsFeatureId,
            'plan_id' => $planId,
        ]);
        DB::table('plan_prices')->where('plan_id', $planId)->update(['price' => '2500.00']);

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.plan.name', 'Professional Plan')
            ->assertJsonPath('subscription.price_snapshot.total', '1000.00');

        $this->assertSame(
            ['employee-management', 'reports'],
            collect($response->json('subscription.features'))->pluck('slug')->sort()->values()->all(),
        );
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/employee-management')
            ->assertOk();
    }

    public function test_plan_with_active_subscription_cannot_be_archived(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SUB-10', 'Archive Guard House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $planId = (int) $planData['plan']['id'];
        DB::table('plans')->where('id', $planId)->update(['is_active' => false]);

        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/plans/{$planId}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan');
        $this->assertDatabaseHas('plans', ['id' => $planId, 'deleted_at' => null]);

        $this->travelTo(Carbon::parse('2027-10-02 09:00:00'));
        app(SubscriptionService::class)->expireOverdueSubscriptions();

        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/plans/{$planId}")
            ->assertNoContent();
        $this->assertNotNull(DB::table('plans')->where('id', $planId)->value('deleted_at'));
    }

    /**
     * @return array{plan: array<string, mixed>, feature_ids: array<int, int>}
     */
    private function createPlanWithFeatures(User $superAdmin): array
    {
        $featureIds = [];

        foreach ([
            ['name' => 'Employee Management', 'slug' => 'employee-management', 'sort_order' => 1],
            ['name' => 'Reports', 'slug' => 'reports', 'sort_order' => 2],
        ] as $feature) {
            $featureIds[] = (int) $this->actingAs($superAdmin)
                ->postJson('/api/admin/features', $feature)
                ->assertCreated()
                ->json('feature.id');
        }

        $plan = $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Professional Plan',
                'slug' => 'professional-plan',
                'description' => 'For growing houses',
                'display_order' => 2,
                'is_active' => true,
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '1000.00',
                        'discount' => '0.00',
                        'duration_days' => 30,
                    ],
                ],
                'feature_ids' => $featureIds,
                'limits' => [
                    'max_employees' => 100,
                    'max_users' => 20,
                ],
            ])
            ->assertCreated()
            ->json('plan');

        return ['plan' => $plan, 'feature_ids' => $featureIds];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPaymentMethod(User $superAdmin): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-methods', [
                'name' => 'bKash Personal',
                'payment_type' => 'bkash',
                'account_number' => '01712345678',
                'account_type' => 'Personal',
                'instructions' => 'Send money and submit the transaction ID.',
                'is_active' => true,
            ])
            ->assertCreated()
            ->json('payment_method');
    }

    private function confirmOrder(User $admin, House $house, int $planId): int
    {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $planId,
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');
    }

    private function submitPayment(
        User $admin,
        House $house,
        int $orderId,
        int $paymentMethodId,
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $paymentMethodId,
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'SUB-'.Str::upper(Str::random(10)),
                'payment_date' => now()->toDateString(),
                'screenshot' => UploadedFile::fake()->image('proof.png', 300, 200),
            ])
            ->assertCreated()
            ->json('payment.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function approvePayment(User $superAdmin, int $paymentId): array
    {
        return $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()
            ->json('payment');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createSubscriptionDirect(
        House $house,
        int $planId,
        int $priceId,
        array $overrides = [],
    ): Subscription {
        return $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $planId,
            'plan_price_id' => $priceId,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'duration_days' => 30,
            'currency' => 'BDT',
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-30',
            'activated_at' => now(),
            'plan_snapshot' => [
                'id' => $planId,
                'name' => 'Professional Plan',
                'slug' => 'professional-plan',
                'description' => 'For growing houses',
                'features' => [
                    ['id' => 1, 'name' => 'Employee Management', 'slug' => 'employee-management'],
                    ['id' => 2, 'name' => 'Reports', 'slug' => 'reports'],
                ],
                'limits' => ['max_employees' => 100, 'max_users' => 20],
            ],
            'price_snapshot' => [
                'plan_price_id' => $priceId,
                'total' => '1000.00',
                'currency' => 'BDT',
            ],
            ...$overrides,
        ]));
    }

    private function attachHouseAdmin(User $superAdmin, House $house, User $member): void
    {
        $permissionIds = [];

        foreach ([
            'plans.view',
            'orders.view',
            'orders.cancel',
            'payments.view',
            'payments.submit',
            'subscriptions.view',
        ] as $permissionName) {
            $permissionId = Permission::query()
                ->where('name', $permissionName)
                ->where('guard_name', 'web')
                ->value('id');

            if ($permissionId === null) {
                $permissionId = $this->actingAs($superAdmin)
                    ->postJson('/api/admin/permissions', ['name' => $permissionName])
                    ->assertCreated()
                    ->json('permission.id');
            }

            $permissionIds[] = $permissionId;
        }

        $roleId = $this->actingAs($superAdmin)
            ->postJson("/api/admin/houses/{$house->getKey()}/roles", [
                'name' => 'Billing Admin',
                'permission_ids' => $permissionIds,
            ])
            ->assertCreated()
            ->json('role.id');

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
                'role_ids' => [$roleId],
                'permission_ids' => [],
            ])
            ->assertOk();
    }

    private function attachMember(User $superAdmin, House $house, User $member): void
    {
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
    }

    /**
     * @template T
     *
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

    private function house(string $code, string $name): House
    {
        return House::create(['code' => $code, 'name' => $name]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }

    private function member(): User
    {
        return User::factory()->create(['legacy_role' => 'member']);
    }
}
