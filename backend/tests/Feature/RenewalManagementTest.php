<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\PlanPrice;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RenewalManagementTest extends TestCase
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

    public function test_active_subscription_renewal_preview_and_confirm_with_duplicate_and_isolation(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $this->getJson('/api/house/renewals')->assertUnauthorized();
        $this->postJson('/api/house/subscriptions/1/renewal/preview', ['billing_cycle' => 'monthly'])
            ->assertUnauthorized();
        $this->postJson('/api/house/subscriptions/1/renewal/confirm', ['billing_cycle' => 'monthly'])
            ->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-REN-1', 'Renewal House One');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plainMember = $this->member();
        $this->attachMember($superAdmin, $house, $plainMember);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $subscription = $this->activateHouse($superAdmin, $house, $admin, $planData, $method);

        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertForbidden();
        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertForbidden();
        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.plan.id', $planData['plan']['id'])
            ->assertJsonPath('checkout.plan.name', 'Professional Plan')
            ->assertJsonPath('checkout.billing_cycle', 'monthly')
            ->assertJsonPath('checkout.duration_days', 30)
            ->assertJsonPath('checkout.plan_price', '1000.00')
            ->assertJsonPath('checkout.total', '1000.00')
            ->assertJsonPath('checkout.currency', 'BDT')
            ->assertJsonPath('renewal.subscription_id', $subscription->id)
            ->assertJsonPath('renewal.mode', 'extension')
            ->assertJsonPath('renewal.current_status', 'active')
            ->assertJsonPath('renewal.current_start_date', '2027-09-01')
            ->assertJsonPath('renewal.current_end_date', '2027-09-30')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-01')
            ->assertJsonPath('renewal.estimated_end_date', '2027-10-30')
            ->assertJsonPath('renewal.starts_on_approval', false)
            ->assertJsonPath('renewal.remaining_days', 30);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'quarterly',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.duration_days', 90)
            ->assertJsonPath('checkout.plan_price', '2500.00')
            ->assertJsonPath('checkout.total', '2500.00')
            ->assertJsonPath('renewal.mode', 'extension')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-01')
            ->assertJsonPath('renewal.estimated_end_date', '2027-12-29');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'weekly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('billing_cycle');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk();

        $this->assertDatabaseCount('subscription_orders', 1);

        $confirmResponse = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.order_type', 'renewal')
            ->assertJsonPath('order.renewal_subscription_id', $subscription->id)
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('order.plan.name', 'Professional Plan')
            ->assertJsonPath('order.billing_cycle', 'monthly')
            ->assertJsonPath('order.duration_days', 30)
            ->assertJsonPath('order.plan_price', '1000.00')
            ->assertJsonPath('order.total', '1000.00')
            ->assertJsonPath('order.currency', 'BDT');

        $orderId = (int) $confirmResponse->json('order.id');
        $order = SubscriptionOrder::query()
            ->withoutGlobalScope(HouseScope::class)
            ->findOrFail($orderId);
        $this->assertSame(SubscriptionOrder::TYPE_RENEWAL, $order->order_type);
        $this->assertSame($subscription->id, $order->renewal_subscription_id);
        $this->assertSame('1000.00', $order->total_amount);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.created',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
        $createdLog = ActivityLog::query()
            ->where('event', 'subscription_order.created')
            ->where('auditable_id', $orderId)
            ->firstOrFail();
        $this->assertSame('renewal', $createdLog->new_values['order_type']);
        $this->assertSame($subscription->id, $createdLog->new_values['renewal_subscription_id']);

        $unchanged = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame('2027-09-30', $unchanged->end_date?->format('Y-m-d'));
        $this->assertDatabaseCount('subscription_renewals', 0);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'A renewal order is already pending for this subscription.');
        $this->assertDatabaseCount('subscription_orders', 2);
        $this->assertSame(
            1,
            SubscriptionOrder::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('order_type', 'renewal')
                ->count(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders')
            ->assertOk()
            ->assertJsonPath('orders.0.id', $orderId)
            ->assertJsonPath('orders.0.order_type', 'renewal')
            ->assertJsonPath('orders.0.renewal_subscription_id', $subscription->id);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonCount(0, 'renewals')
            ->assertJsonPath('meta.total', 0);

        $secondHouse = $this->house('HOUSE-REN-2', 'Renewal House Two');
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonCount(0, 'renewals');
    }

    public function test_renewal_payment_approval_extends_active_subscription_and_preserves_history(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-REN-3', 'Extend House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $subscription = $this->activateHouse($superAdmin, $house, $admin, $planData, $method);
        $originalActivatedAt = $subscription->activated_at?->toIso8601String();

        $orderId = $this->confirmRenewal($admin, $house, $subscription->id, 'monthly');
        $paymentId = $this->submitPayment($admin, $house, $orderId, '1000.00', $method['id']);
        $payment = DB::table('payment_submissions')->where('id', $paymentId)->first();
        $transactionId = (string) $payment->transaction_id;

        $beforeApproval = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame('2027-09-30', $beforeApproval->end_date?->format('Y-m-d'));
        $this->assertDatabaseCount('subscription_renewals', 0);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertOk();

        $this->approvePayment($superAdmin, $paymentId);

        $extended = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame(SubscriptionStatus::Active, $extended->status);
        $this->assertSame('2027-09-01', $extended->start_date?->format('Y-m-d'));
        $this->assertSame('2027-10-30', $extended->end_date?->format('Y-m-d'));
        $this->assertSame(60, $extended->remainingDays());
        $this->assertSame($originalActivatedAt, $extended->activated_at?->toIso8601String());
        $this->assertTrue($extended->hasAccess());
        $this->assertDatabaseCount('subscriptions', 1);

        $renewal = SubscriptionRenewal::query()
            ->withoutGlobalScope(HouseScope::class)
            ->firstOrFail();
        $this->assertSame($subscription->id, $renewal->subscription_id);
        $this->assertSame($orderId, $renewal->subscription_order_id);
        $this->assertSame($paymentId, $renewal->payment_id);
        $this->assertSame('extension', $renewal->renewal_type);
        $this->assertSame('active', $renewal->previous_status);
        $this->assertSame('2027-09-01', $renewal->previous_start_date?->format('Y-m-d'));
        $this->assertSame('2027-09-30', $renewal->previous_end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-01', $renewal->new_start_date?->format('Y-m-d'));
        $this->assertSame('2027-10-30', $renewal->new_end_date?->format('Y-m-d'));
        $this->assertSame(30, $renewal->duration_days);
        $this->assertSame('monthly', $renewal->billing_cycle);
        $this->assertSame('1000.00', $renewal->amount);
        $this->assertSame('BDT', $renewal->currency);
        $this->assertSame($superAdmin->id, $renewal->approved_by);
        $this->assertNotNull($renewal->approved_at);
        $this->assertSame('Professional Plan', $renewal->plan_snapshot['name']);
        $this->assertSame('1000.00', $renewal->price_snapshot['total']);

        $renewedLog = ActivityLog::query()
            ->where('event', 'subscription.renewed')
            ->where('auditable_type', Subscription::class)
            ->where('auditable_id', $subscription->id)
            ->firstOrFail();
        $this->assertSame($superAdmin->id, $renewedLog->user_id);
        $this->assertSame('active', $renewedLog->old_values['status']);
        $this->assertSame('2027-09-30', $renewedLog->old_values['end_date']);
        $this->assertSame('extension', $renewedLog->new_values['renewal_type']);
        $this->assertSame('2027-10-30', $renewedLog->new_values['end_date']);
        $this->assertSame($renewal->id, $renewedLog->new_values['renewal_id']);
        $this->assertSame('2027-09-30', $renewedLog->new_values['previous_end_date']);
        $this->assertSame('2027-10-01', $renewedLog->new_values['start_date']);

        $history = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('renewals.0.subscription_id', $subscription->id)
            ->assertJsonPath('renewals.0.order_id', $orderId)
            ->assertJsonPath('renewals.0.renewal_type', 'extension')
            ->assertJsonPath('renewals.0.previous_status', 'active')
            ->assertJsonPath('renewals.0.previous_end_date', '2027-09-30')
            ->assertJsonPath('renewals.0.new_start_date', '2027-10-01')
            ->assertJsonPath('renewals.0.new_end_date', '2027-10-30')
            ->assertJsonPath('renewals.0.amount', '1000.00')
            ->assertJsonPath('renewals.0.currency', 'BDT')
            ->assertJsonPath('renewals.0.plan.name', 'Professional Plan')
            ->assertJsonPath('renewals.0.payment_id', $paymentId)
            ->assertJsonPath('renewals.0.transaction_id', $transactionId)
            ->assertJsonPath('renewals.0.approved_by.id', $superAdmin->id);

        $this->assertNotEmpty($history->json('renewals.0.order_number'));
        $this->assertNotEmpty($history->json('renewals.0.approved_at'));

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409);
        $this->assertSame(
            '2027-10-30',
            $this->withHouseContext(
                $house,
                fn (): string => Subscription::query()->findOrFail($subscription->id)->end_date?->format('Y-m-d') ?? '',
            ),
        );
        $this->assertDatabaseCount('subscription_renewals', 1);
        $this->assertSame(
            1,
            ActivityLog::query()->where('event', 'subscription.renewed')->count(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('renewal.current_end_date', '2027-10-30')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-31')
            ->assertJsonPath('renewal.estimated_end_date', '2027-11-29');

        $secondOrderId = $this->confirmRenewal($admin, $house, $subscription->id, 'monthly');
        $secondPaymentId = $this->submitPayment($admin, $house, $secondOrderId, '1000.00', $method['id']);
        $this->approvePayment($superAdmin, $secondPaymentId);

        $twiceExtended = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame('2027-11-29', $twiceExtended->end_date?->format('Y-m-d'));
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('subscription_renewals', 2);
        $this->assertSame(
            2,
            ActivityLog::query()->where('event', 'subscription.renewed')->count(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonCount(2, 'renewals')
            ->assertJsonPath('renewals.0.order_id', $secondOrderId)
            ->assertJsonPath('renewals.0.previous_end_date', '2027-10-30')
            ->assertJsonPath('renewals.0.new_start_date', '2027-10-31')
            ->assertJsonPath('renewals.0.new_end_date', '2027-11-29')
            ->assertJsonPath('renewals.1.order_id', $orderId)
            ->assertJsonPath('renewals.1.previous_end_date', '2027-09-30')
            ->assertJsonPath('renewals.1.new_end_date', '2027-10-30');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertOk();
    }

    public function test_expired_subscription_renewal_restarts_from_approval_date(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-REN-4', 'Expired Renewal House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $subscription = $this->activateHouse($superAdmin, $house, $admin, $planData, $method);

        $this->travelTo(Carbon::parse('2027-10-10 10:00:00'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.status', 'expired')
            ->assertJsonPath('subscription.end_date', '2027-09-30')
            ->assertJsonPath('subscription.remaining_days', 0);
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.total', '1000.00')
            ->assertJsonPath('renewal.mode', 'restart')
            ->assertJsonPath('renewal.current_status', 'expired')
            ->assertJsonPath('renewal.current_start_date', '2027-09-01')
            ->assertJsonPath('renewal.current_end_date', '2027-09-30')
            ->assertJsonPath('renewal.estimated_start_date', '2027-10-10')
            ->assertJsonPath('renewal.estimated_end_date', '2027-11-08')
            ->assertJsonPath('renewal.starts_on_approval', true)
            ->assertJsonPath('renewal.remaining_days', 0);

        $orderId = $this->confirmRenewal($admin, $house, $subscription->id, 'monthly');
        $paymentId = $this->submitPayment($admin, $house, $orderId, '1000.00', $method['id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');

        $this->approvePayment($superAdmin, $paymentId);

        $restarted = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame(SubscriptionStatus::Active, $restarted->status);
        $this->assertSame('2027-10-10', $restarted->start_date?->format('Y-m-d'));
        $this->assertSame('2027-11-08', $restarted->end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-10', $restarted->activated_at?->format('Y-m-d'));
        $this->assertSame(30, $restarted->remainingDays());
        $this->assertTrue($restarted->hasAccess());
        $this->assertDatabaseCount('subscriptions', 1);

        $renewal = SubscriptionRenewal::query()
            ->withoutGlobalScope(HouseScope::class)
            ->firstOrFail();
        $this->assertSame('restart', $renewal->renewal_type);
        $this->assertSame('expired', $renewal->previous_status);
        $this->assertSame('2027-09-01', $renewal->previous_start_date?->format('Y-m-d'));
        $this->assertSame('2027-09-30', $renewal->previous_end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-10', $renewal->new_start_date?->format('Y-m-d'));
        $this->assertSame('2027-11-08', $renewal->new_end_date?->format('Y-m-d'));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'subscription.renewed',
            'auditable_type' => Subscription::class,
            'auditable_id' => $subscription->id,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertOk();
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.start_date', '2027-10-10')
            ->assertJsonPath('subscription.end_date', '2027-11-08')
            ->assertJsonPath('subscription.remaining_days', 30);
        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonPath('renewals.0.renewal_type', 'restart')
            ->assertJsonPath('renewals.0.previous_status', 'expired');
    }

    public function test_rejected_renewal_payment_does_not_extend_and_non_renewable_statuses_are_blocked(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-REN-5', 'Rejected Renewal House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $planData = $this->createPlanWithFeatures($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $subscription = $this->activateHouse($superAdmin, $house, $admin, $planData, $method);

        $cancelledOrderId = $this->confirmRenewal($admin, $house, $subscription->id, 'monthly');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$cancelledOrderId}/cancel")
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled');

        $orderId = $this->confirmRenewal($admin, $house, $subscription->id, 'monthly');
        $paymentId = $this->submitPayment($admin, $house, $orderId, '1000.00', $method['id']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", [
                'rejection_reason' => 'Transaction could not be verified.',
            ])
            ->assertOk()
            ->assertJsonPath('payment.status', 'rejected');

        $unchanged = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscription->id),
        );
        $this->assertSame('2027-09-30', $unchanged->end_date?->format('Y-m-d'));
        $this->assertSame(SubscriptionStatus::Active, $unchanged->status);
        $this->assertDatabaseCount('subscription_renewals', 0);
        $this->assertSame(
            0,
            ActivityLog::query()->where('event', 'subscription.renewed')->count(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonCount(0, 'renewals');

        $cancelledHouse = $this->house('HOUSE-REN-6', 'Cancelled Subscription House');
        $cancelledAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $cancelledHouse, $cancelledAdmin);
        $priceId = (int) PlanPrice::query()
            ->where('plan_id', $planData['plan']['id'])
            ->where('billing_cycle', 'monthly')
            ->value('id');
        $cancelledSubscription = $this->createSubscriptionDirect(
            $cancelledHouse,
            (int) $planData['plan']['id'],
            $priceId,
            SubscriptionStatus::Cancelled,
        );

        $this->actingAs($cancelledAdmin)
            ->withSession(['active_house_id' => $cancelledHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$cancelledSubscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only active or expired subscriptions can be renewed (current status: cancelled).');
        $this->actingAs($cancelledAdmin)
            ->withSession(['active_house_id' => $cancelledHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$cancelledSubscription->id}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only active or expired subscriptions can be renewed (current status: cancelled).');

        $inactiveHouse = $this->house('HOUSE-REN-7', 'Inactive Plan Renewal House');
        $inactiveAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $inactiveHouse, $inactiveAdmin);
        $inactiveSubscription = $this->createSubscriptionDirect(
            $inactiveHouse,
            (int) $planData['plan']['id'],
            $priceId,
            SubscriptionStatus::Active,
        );

        DB::table('plans')
            ->where('id', $planData['plan']['id'])
            ->update(['is_active' => false]);

        $this->actingAs($inactiveAdmin)
            ->withSession(['active_house_id' => $inactiveHouse->getKey()])
            ->postJson("/api/house/subscriptions/{$inactiveSubscription->id}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plan_id');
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
                    [
                        'billing_cycle' => 'quarterly',
                        'price' => '2500.00',
                        'discount' => '0.00',
                        'duration_days' => 90,
                    ],
                    [
                        'billing_cycle' => 'yearly',
                        'price' => '9000.00',
                        'discount' => '0.00',
                        'duration_days' => 365,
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

    private function confirmRenewal(
        User $admin,
        House $house,
        int $subscriptionId,
        string $cycle,
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionId}/renewal/confirm", [
                'billing_cycle' => $cycle,
            ])
            ->assertCreated()
            ->json('order.id');
    }

    private function submitPayment(
        User $admin,
        House $house,
        int $orderId,
        string $amount,
        int $paymentMethodId,
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $paymentMethodId,
                'amount' => $amount,
                'sender_number' => '01712345678',
                'transaction_id' => 'REN-'.Str::upper(Str::random(10)),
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
     * @param  array{plan: array<string, mixed>, feature_ids: array<int, int>}  $planData
     * @param  array<string, mixed>  $method
     */
    private function activateHouse(
        User $superAdmin,
        House $house,
        User $admin,
        array $planData,
        array $method,
    ): Subscription {
        $orderId = $this->confirmOrder($admin, $house, (int) $planData['plan']['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, '1000.00', (int) $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        return $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );
    }

    private function createSubscriptionDirect(
        House $house,
        int $planId,
        int $priceId,
        SubscriptionStatus $status,
    ): Subscription {
        return $this->withHouseContext($house, fn (): Subscription => Subscription::create([
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => null,
            'plan_id' => $planId,
            'plan_price_id' => $priceId,
            'status' => $status,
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
