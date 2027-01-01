<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionRenewal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class BillingConcurrencyTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
    }

    public function test_duplicate_payment_approval_is_idempotent(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CONC-1', 'Duplicate Approval House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('payment.order.status', 'paid');

        foreach (['approve', 'reject'] as $action) {
            $this->actingAs($superAdmin)
                ->postJson(
                    "/api/admin/payments/{$paymentId}/{$action}",
                    $action === 'reject' ? ['rejection_reason' => 'Duplicate'] : [],
                )
                ->assertStatus(409)
                ->assertJsonPath('message', 'This payment has already been approved.');
        }

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'paid',
        ]);
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('event', 'payment.approved')
                ->where('auditable_id', $paymentId)
                ->count(),
        );
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('event', 'subscription.activated')
                ->count(),
        );

        $this->withHouseContext($house, function (): void {
            $this->assertSame(1, Subscription::query()->count());
            $this->assertSame(1, Invoice::query()->count());
        });
    }

    public function test_concurrent_checkout_and_renewal_confirm_allow_only_one_pending_order(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CONC-2', 'Concurrent Checkout House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $checkout = fn () => $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ]);

        $orderId = (int) $checkout()->assertCreated()->json('order.id');

        $checkout()
            ->assertStatus(409)
            ->assertJsonPath('message', 'A pending checkout already exists for this House.');
        $checkout()
            ->assertStatus(409)
            ->assertJsonPath('message', 'A pending checkout already exists for this House.');

        $this->assertDatabaseCount('subscription_orders', 1);

        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $subscriptionId = (int) $this->withHouseContext(
            $house,
            fn (): int => (int) Subscription::query()->value('id'),
        );

        $renewalConfirm = fn () => $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionId}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ]);

        $renewalOrderId = (int) $renewalConfirm()->assertCreated()->json('order.id');

        $renewalConfirm()
            ->assertStatus(409)
            ->assertJsonPath('message', 'A renewal order is already pending for this subscription.');
        $renewalConfirm()
            ->assertStatus(409)
            ->assertJsonPath('message', 'A renewal order is already pending for this subscription.');

        $this->assertDatabaseCount('subscription_orders', 2);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $renewalOrderId,
            'order_type' => 'renewal',
            'status' => 'pending_payment',
        ]);

        $renewalPaymentId = $this->submitPayment($admin, $house, $renewalOrderId, $method['id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$renewalOrderId}/payments", [
                'payment_method_id' => $method['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'CONCURRENT-RENEWAL-2',
                'payment_date' => '2027-09-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertStatus(409);

        $this->approvePayment($superAdmin, $renewalPaymentId);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$renewalPaymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been approved.');

        $subscription = $this->withHouseContext(
            $house,
            fn (): Subscription => Subscription::query()->findOrFail($subscriptionId),
        );

        $this->assertSame('2027-09-01', $subscription->start_date?->format('Y-m-d'));
        $this->assertSame('2027-10-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        $this->withHouseContext($house, function (): void {
            $this->assertSame(1, Subscription::query()->count());
            $this->assertSame(1, SubscriptionRenewal::query()->count());
        });
        $this->assertSame(2, Invoice::query()->withoutGlobalScope(HouseScope::class)->count());
    }

    public function test_duplicate_transaction_ids_and_parallel_active_subscriptions_are_blocked(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $houseA = $this->house('HOUSE-CONC-3', 'Duplicate Transaction House A');
        $houseB = $this->house('HOUSE-CONC-4', 'Duplicate Transaction House B');
        $adminA = $this->member();
        $adminB = $this->member();
        $this->attachHouseAdmin($superAdmin, $houseA, $adminA);
        $this->attachHouseAdmin($superAdmin, $houseB, $adminB);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);

        $orderA = $this->confirmOrder($adminA, $houseA, $plan['id']);
        $orderB = $this->confirmOrder($adminB, $houseB, $plan['id']);

        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->post("/api/house/orders/{$orderA}/payments", [
                'payment_method_id' => $method['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => ' dup-txn-1 ',
                'payment_date' => '2027-09-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertCreated()
            ->assertJsonPath('payment.transaction_id', 'DUP-TXN-1');

        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->post("/api/house/orders/{$orderB}/payments", [
                'payment_method_id' => $method['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'Dup-Txn-1',
                'payment_date' => '2027-09-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['transaction_id']);

        $this->assertSame(
            1,
            PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count(),
        );

        $firstPayment = (int) PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('transaction_id', 'DUP-TXN-1')
            ->value('id');
        $this->approvePayment($superAdmin, $firstPayment);

        $subscription = $this->withHouseContext(
            $houseA,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );

        $this->withHouseContext($houseA, function () use ($subscription): void {
            try {
                Subscription::create([
                    'house_id' => (string) $subscription->house_id,
                    'subscription_order_id' => null,
                    'plan_id' => $subscription->plan_id,
                    'plan_price_id' => $subscription->plan_price_id,
                    'status' => SubscriptionStatus::Active,
                    'billing_cycle' => 'monthly',
                    'duration_days' => 30,
                    'currency' => 'BDT',
                    'start_date' => '2027-09-01',
                    'end_date' => '2027-09-30',
                    'activated_at' => now(),
                    'plan_snapshot' => $subscription->plan_snapshot,
                    'price_snapshot' => $subscription->price_snapshot,
                ]);
                $this->fail('A House must not have two active subscriptions.');
            } catch (QueryException) {
                $this->assertSame(1, Subscription::query()->where('status', 'active')->count());
            }
        });

        // A second paid order supersedes the current active subscription instead of creating a parallel one.
        $secondOrder = $this->confirmOrder($adminA, $houseA, $plan['id']);
        $secondPayment = $this->submitPayment($adminA, $houseA, $secondOrder, $method['id'], [
            'transaction_id' => 'DUP-TXN-2',
        ]);
        $this->approvePayment($superAdmin, $secondPayment);

        $this->withHouseContext($houseA, function () use ($subscription): void {
            $this->assertSame(1, Subscription::query()->where('status', 'active')->count());
            $this->assertSame(2, Subscription::query()->count());
            $this->assertSame(
                SubscriptionStatus::Cancelled,
                Subscription::query()->findOrFail($subscription->getKey())->status,
            );
        });

        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderA,
            'status' => SubscriptionOrderStatus::Paid->value,
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderB,
            'status' => SubscriptionOrderStatus::PendingPayment->value,
        ]);
        $this->assertSame(
            0,
            PaymentSubmission::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('status', PaymentStatus::PendingVerification->value)
                ->count(),
        );
    }
}
