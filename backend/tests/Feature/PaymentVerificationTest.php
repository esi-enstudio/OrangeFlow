<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Events\PaymentApproved;
use App\Events\PaymentRejected;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Services\SubscriptionOrderService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PaymentVerificationTest extends TestCase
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

    public function test_super_admin_payment_dashboard_list_detail_and_proof(): void
    {
        $this->travelTo(Carbon::parse('2027-08-01 10:00:00'));

        foreach ([
            '/api/admin/payments',
            '/api/admin/payments/summary',
            '/api/admin/payments/1',
            '/api/admin/payments/1/proof',
        ] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $this->postJson('/api/admin/payments/1/approve')->assertUnauthorized();
        $this->postJson('/api/admin/payments/1/reject', ['rejection_reason' => 'Invalid'])->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $member = $this->member();

        $this->actingAs($member)->getJson('/api/admin/payments')->assertForbidden();
        $this->actingAs($member)->getJson('/api/admin/payments/summary')->assertForbidden();
        $this->actingAs($member)->getJson('/api/admin/payments/1')->assertForbidden();
        $this->actingAs($member)->getJson('/api/admin/payments/1/proof')->assertForbidden();
        $this->actingAs($member)->postJson('/api/admin/payments/1/approve')->assertForbidden();
        $this->actingAs($member)
            ->postJson('/api/admin/payments/1/reject', ['rejection_reason' => 'Invalid'])
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments/summary')
            ->assertOk()
            ->assertJsonPath('summary.total_payments', 0)
            ->assertJsonPath('summary.pending_payments', 0)
            ->assertJsonPath('summary.approved_payments', 0)
            ->assertJsonPath('summary.rejected_payments', 0)
            ->assertJsonPath('summary.total_collected_amount', '0.00')
            ->assertJsonPath('summary.currency', 'BDT');

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments')
            ->assertOk()
            ->assertJsonCount(0, 'payments')
            ->assertJsonPath('meta.total', 0);

        $house = $this->house('HOUSE-VERIFY-1', 'Verification House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id'], [
            'transaction_id' => 'VERIFICATION-TXN-1',
            'payment_date' => '2027-08-01',
        ]);

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments/summary')
            ->assertOk()
            ->assertJsonPath('summary.total_payments', 1)
            ->assertJsonPath('summary.pending_payments', 1)
            ->assertJsonPath('summary.approved_payments', 0)
            ->assertJsonPath('summary.rejected_payments', 0)
            ->assertJsonPath('summary.total_collected_amount', '0.00');

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments')
            ->assertOk()
            ->assertJsonCount(1, 'payments')
            ->assertJsonPath('payments.0.id', $paymentId)
            ->assertJsonPath('payments.0.transaction_id', 'VERIFICATION-TXN-1')
            ->assertJsonPath('payments.0.status', 'pending_verification')
            ->assertJsonPath('payments.0.house.code', 'HOUSE-VERIFY-1')
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?status=pending_verification')
            ->assertOk()
            ->assertJsonCount(1, 'payments');
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?status=approved')
            ->assertOk()
            ->assertJsonCount(0, 'payments');
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?status=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?house_id='.$house->getKey())
            ->assertOk()
            ->assertJsonCount(1, 'payments');
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?order_id='.$orderId)
            ->assertOk()
            ->assertJsonCount(1, 'payments');
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?transaction_id=verification-txn')
            ->assertOk()
            ->assertJsonCount(1, 'payments');
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?per_page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $detail = $this->actingAs($superAdmin)
            ->getJson("/api/admin/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'pending_verification')
            ->assertJsonPath('payment.status_label', 'Pending verification')
            ->assertJsonPath('payment.amount', '1000.00')
            ->assertJsonPath('payment.currency', 'BDT')
            ->assertJsonPath('payment.sender_number', '01712345678')
            ->assertJsonPath('payment.transaction_id', 'VERIFICATION-TXN-1')
            ->assertJsonPath('payment.payment_date', '2027-08-01')
            ->assertJsonPath('payment.proof_available', true)
            ->assertJsonPath('payment.proof_url', "/api/admin/payments/{$paymentId}/proof")
            ->assertJsonPath('payment.verified_by', null)
            ->assertJsonPath('payment.verified_at', null)
            ->assertJsonPath('payment.rejection_reason', null)
            ->assertJsonPath('payment.submitted_by.id', $admin->id)
            ->assertJsonPath('payment.submitted_by.name', $admin->name)
            ->assertJsonPath('payment.payment_method.name', 'bKash Personal')
            ->assertJsonPath('payment.payment_method.payment_type', 'bkash')
            ->assertJsonPath('payment.payment_method.account_number', '01712345678')
            ->assertJsonPath('payment.house.id', (string) $house->getKey())
            ->assertJsonPath('payment.house.name', 'Verification House')
            ->assertJsonPath('payment.house.code', 'HOUSE-VERIFY-1')
            ->assertJsonPath('payment.order.id', $orderId)
            ->assertJsonPath('payment.order.status', 'payment_submitted')
            ->assertJsonPath('payment.order.plan.name', 'Professional Plan')
            ->assertJsonPath('payment.order.total', '1000.00')
            ->assertJsonPath('payment.order.currency', 'BDT');

        $this->assertIsString($detail->json('payment.order.order_number'));

        $proofResponse = $this->actingAs($superAdmin)
            ->get("/api/admin/payments/{$paymentId}/proof")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $streamed = $proofResponse->streamedContent();
        $this->assertIsString($streamed);
        $imageSize = getimagesizefromstring($streamed);
        $this->assertIsArray($imageSize);
        $this->assertSame('image/webp', $imageSize['mime']);

        $this->actingAs($superAdmin)->getJson('/api/admin/payments/999999')->assertNotFound();
        $this->actingAs($superAdmin)->get('/api/admin/payments/999999/proof')->assertNotFound();
        $this->actingAs($superAdmin)->postJson('/api/admin/payments/999999/approve')->assertNotFound();
        $this->actingAs($superAdmin)
            ->postJson('/api/admin/payments/999999/reject', ['rejection_reason' => 'Invalid'])
            ->assertNotFound();
    }

    public function test_super_admin_approves_payment_with_paid_order_audit_notification_and_event(): void
    {
        $this->travelTo(Carbon::parse('2027-08-02 10:00:00'));
        Event::fake([PaymentApproved::class, PaymentRejected::class]);

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-VERIFY-2', 'Approve Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id'], [
            'payment_date' => '2027-08-02',
        ]);

        $orderNumber = SubscriptionOrder::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($orderId)
            ->value('order_number');

        $response = $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('payment.status_label', 'Approved')
            ->assertJsonPath('payment.verified_by.id', $superAdmin->id)
            ->assertJsonPath('payment.verified_by.name', $superAdmin->name)
            ->assertJsonPath('payment.rejection_reason', null)
            ->assertJsonPath('payment.order.status', 'paid')
            ->assertJsonPath('payment.order.status_label', 'Paid')
            ->assertJsonPath('payment.proof_url', "/api/admin/payments/{$paymentId}/proof");

        $this->assertIsString($response->json('payment.verified_at'));

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'approved',
            'verified_by' => $superAdmin->id,
            'rejection_reason' => null,
        ]);
        $this->assertNotNull(
            PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->findOrFail($paymentId)->verified_at,
        );
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'paid',
        ]);

        $approvedLog = ActivityLog::query()
            ->where('event', 'payment.approved')
            ->where('auditable_type', PaymentSubmission::class)
            ->where('auditable_id', $paymentId)
            ->firstOrFail();
        $this->assertSame($superAdmin->id, $approvedLog->user_id);
        $this->assertSame('pending_verification', $approvedLog->old_values['status']);
        $this->assertSame('approved', $approvedLog->new_values['status']);
        $this->assertSame('pending_verification', $approvedLog->new_values['previous_status']);
        $this->assertSame('approved', $approvedLog->new_values['new_status']);
        $this->assertSame($superAdmin->id, $approvedLog->new_values['verified_by']);
        $this->assertNotNull($approvedLog->new_values['verified_at']);
        $this->assertNull($approvedLog->new_values['rejection_reason']);
        $this->assertSame($orderNumber, $approvedLog->new_values['order_number']);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'subscription_order.paid',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        Event::assertDispatched(
            PaymentApproved::class,
            fn (PaymentApproved $event): bool => $event->payment->getKey() === $paymentId
                && $event->payment->status === PaymentStatus::Approved,
        );
        Event::assertNotDispatched(PaymentRejected::class);

        $allNotifications = $admin->notifications()->get();
        $approvalNotifications = $allNotifications->filter(
            fn ($notification): bool => ($notification->data['type'] ?? null) === 'payment.approved',
        );
        $this->assertCount(1, $approvalNotifications);
        $approvalData = $approvalNotifications->first()->data;
        $this->assertSame($paymentId, (int) $approvalData['payment_id']);
        $this->assertSame($orderNumber, $approvalData['order_number']);
        $this->assertSame('1000.00', $approvalData['amount']);
        $this->assertSame('BDT', $approvalData['currency']);
        $this->assertSame('payment.approved', $approvalData['type']);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.approved']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been approved.');
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", ['rejection_reason' => 'Too late'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been approved.');
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('event', 'payment.approved')
                ->where('auditable_id', $paymentId)
                ->count(),
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('payment.verified_by.name', $superAdmin->name)
            ->assertJsonPath('payment.rejection_reason', null)
            ->assertJsonPath('payment.order.status', 'paid');

        $this->withHouseContext($house, function () use ($paymentId): void {
            $payment = PaymentSubmission::query()->findOrFail($paymentId);
            $this->assertSame(PaymentStatus::Approved, $payment->status);

            $payment->status = PaymentStatus::Rejected;
            $payment->rejection_reason = 'Changed after approval';

            try {
                $payment->save();
                $this->fail('Approved payments must be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be modified', $exception->getMessage());
            }

            $payment->refresh();

            try {
                $payment->delete();
                $this->fail('Approved payments must never be deletable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
            }

            $this->assertSame(PaymentStatus::Approved, $payment->refresh()->status);
        });
    }

    public function test_super_admin_rejects_payment_with_reason_and_keeps_order_submitted(): void
    {
        $this->travelTo(Carbon::parse('2027-08-03 10:00:00'));
        Event::fake([PaymentApproved::class, PaymentRejected::class]);

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-VERIFY-3', 'Reject Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", ['rejection_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", [
                'rejection_reason' => '  Transaction reference is invalid  ',
            ])
            ->assertOk()
            ->assertJsonPath('payment.status', 'rejected')
            ->assertJsonPath('payment.status_label', 'Rejected')
            ->assertJsonPath('payment.rejection_reason', 'Transaction reference is invalid')
            ->assertJsonPath('payment.verified_by.id', $superAdmin->id)
            ->assertJsonPath('payment.verified_by.name', $superAdmin->name)
            ->assertJsonPath('payment.order.status', 'payment_submitted');

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'rejected',
            'verified_by' => $superAdmin->id,
            'rejection_reason' => 'Transaction reference is invalid',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'payment_submitted',
        ]);

        $rejectedLog = ActivityLog::query()
            ->where('event', 'payment.rejected')
            ->where('auditable_type', PaymentSubmission::class)
            ->where('auditable_id', $paymentId)
            ->firstOrFail();
        $this->assertSame($superAdmin->id, $rejectedLog->user_id);
        $this->assertSame('pending_verification', $rejectedLog->old_values['status']);
        $this->assertSame('rejected', $rejectedLog->new_values['status']);
        $this->assertSame('pending_verification', $rejectedLog->new_values['previous_status']);
        $this->assertSame('rejected', $rejectedLog->new_values['new_status']);
        $this->assertSame($superAdmin->id, $rejectedLog->new_values['verified_by']);
        $this->assertNotNull($rejectedLog->new_values['verified_at']);
        $this->assertSame('Transaction reference is invalid', $rejectedLog->new_values['rejection_reason']);

        Event::assertDispatched(
            PaymentRejected::class,
            fn (PaymentRejected $event): bool => $event->payment->getKey() === $paymentId
                && $event->payment->status === PaymentStatus::Rejected,
        );
        Event::assertNotDispatched(PaymentApproved::class);
        $this->assertDatabaseCount('notifications', 2);
        $rejectedNotification = $admin->notifications()->get()->first(
            fn ($notification): bool => ($notification->data['type'] ?? null) === 'payment.rejected',
        );
        $this->assertNotNull($rejectedNotification);
        $this->assertSame('Transaction reference is invalid', $rejectedNotification->data['rejection_reason']);
        $this->assertIsString($rejectedNotification->data['order_number'] ?? null);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/reject", ['rejection_reason' => 'Again'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been rejected.');
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment has already been rejected.');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('payment.status', 'rejected')
            ->assertJsonPath('payment.rejection_reason', 'Transaction reference is invalid')
            ->assertJsonPath('payment.verified_by.name', $superAdmin->name);
    }

    public function test_approval_is_blocked_on_amount_mismatch_and_non_payable_order(): void
    {
        $this->travelTo(Carbon::parse('2027-08-04 10:00:00'));
        Event::fake([PaymentApproved::class, PaymentRejected::class]);

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-VERIFY-4', 'Mismatch Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        DB::table('payment_submissions')
            ->where('id', $paymentId)
            ->update(['amount' => '999.00']);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Payment amount does not match the order total.');

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'pending_verification',
            'verified_by' => null,
            'verified_at' => null,
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'payment_submitted',
        ]);

        $secondHouse = $this->house('HOUSE-VERIFY-5', 'Cancelled Order House');
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);
        $secondOrderId = $this->confirmOrder($secondAdmin, $secondHouse, $plan['id']);
        $secondPaymentId = $this->submitPayment($secondAdmin, $secondHouse, $secondOrderId, $method['id']);

        $this->withHouseContext($secondHouse, function () use ($secondOrderId): void {
            $order = SubscriptionOrder::query()->findOrFail($secondOrderId);
            app(SubscriptionOrderService::class)->transition(
                $order,
                SubscriptionOrderStatus::Cancelled,
                null,
            );
        });

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$secondPaymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Order status cannot transition from cancelled to paid.');

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $secondPaymentId,
            'status' => 'pending_verification',
            'verified_by' => null,
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $secondOrderId,
            'status' => 'cancelled',
        ]);
        Event::assertNotDispatched(PaymentApproved::class);
    }

    public function test_verification_details_require_status_change_and_inactive_house_blocks_approval(): void
    {
        $this->travelTo(Carbon::parse('2027-08-05 10:00:00'));
        Event::fake([PaymentApproved::class, PaymentRejected::class]);

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-VERIFY-6', 'Inactive House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        $this->withHouseContext($house, function () use ($paymentId, $superAdmin): void {
            $payment = PaymentSubmission::query()->findOrFail($paymentId);
            $payment->verified_by = $superAdmin->id;

            try {
                $payment->save();
                $this->fail('Verification details require a status change.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString(
                    'can only be set with a status change',
                    $exception->getMessage(),
                );
            }
        });

        DB::table('tenants')->where('id', $house->getKey())->update(['is_active' => false]);

        $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Payments for an inactive House cannot be verified.');

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'pending_verification',
            'verified_by' => null,
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'payment_submitted',
        ]);
        Event::assertNotDispatched(PaymentApproved::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrderPlan(User $superAdmin): array
    {
        $featureId = $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Employee Management',
                'slug' => 'employee-management',
                'sort_order' => 1,
            ])
            ->assertCreated()
            ->json('feature.id');

        return $this->actingAs($superAdmin)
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
                'feature_ids' => [$featureId],
                'limits' => [
                    'max_employees' => 100,
                    'max_users' => 20,
                ],
            ])
            ->assertCreated()
            ->json('plan');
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submitPayment(
        User $admin,
        House $house,
        int $orderId,
        int $paymentMethodId,
        array $overrides = [],
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $paymentMethodId,
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'VERIFY-'.Str::upper(Str::random(10)),
                'payment_date' => '2027-08-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 300, 200),
                ...$overrides,
            ])
            ->assertCreated()
            ->json('payment.id');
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
