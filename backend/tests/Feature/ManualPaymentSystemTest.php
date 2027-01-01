<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\House;
use App\Models\PaymentMethod;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ManualPaymentSystemTest extends TestCase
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

    public function test_super_admin_manages_manual_payment_methods_and_logos(): void
    {
        $superAdmin = $this->superAdmin();
        $member = $this->member();

        $this->getJson('/api/admin/payment-methods')->assertUnauthorized();
        $this->postJson('/api/admin/payment-methods', [
            'name' => 'bKash',
            'payment_type' => 'bkash',
            'account_number' => '01712345678',
            'account_type' => 'Personal',
        ])->assertUnauthorized();

        $this->actingAs($member)
            ->getJson('/api/admin/payment-methods')
            ->assertForbidden();
        $this->actingAs($member)
            ->postJson('/api/admin/payment-methods', [
                'name' => 'bKash',
                'payment_type' => 'bkash',
                'account_number' => '01712345678',
                'account_type' => 'Personal',
            ])
            ->assertForbidden();

        $this->actingAs($superAdmin);

        $bkashResponse = $this->post('/api/admin/payment-methods', [
            'name' => '  bKash Personal ',
            'payment_type' => 'BKASH',
            'account_number' => ' 01712345678 ',
            'account_type' => ' Personal ',
            'instructions' => ' Send money and use the transaction ID. ',
            'is_active' => true,
            'logo' => UploadedFile::fake()->image('bkash.png', 300, 200),
        ]);

        $bkashResponse
            ->assertCreated()
            ->assertJsonPath('payment_method.name', 'bKash Personal')
            ->assertJsonPath('payment_method.payment_type', 'bkash')
            ->assertJsonPath('payment_method.payment_type_label', 'bKash')
            ->assertJsonPath('payment_method.account_number', '01712345678')
            ->assertJsonPath('payment_method.account_type', 'Personal')
            ->assertJsonPath('payment_method.instructions', 'Send money and use the transaction ID.')
            ->assertJsonPath('payment_method.is_active', true)
            ->assertJsonPath('payment_method.requires_sender_number', true);

        $bkashId = (int) $bkashResponse->json('payment_method.id');
        $bkashUrl = (string) $bkashResponse->json('payment_method.logo_url');
        $this->assertStringContainsString('/storage/payment-methods/', $bkashUrl);

        $bkash = PaymentMethod::query()->findOrFail($bkashId);
        $bkashLogoPath = (string) $bkash->logo_path;
        $this->assertStringStartsWith('payment-methods/', $bkashLogoPath);
        $this->assertStringEndsWith('.webp', $bkashLogoPath);
        Storage::disk('public')->assertExists($bkashLogoPath);
        $imageSize = getimagesizefromstring((string) Storage::disk('public')->get($bkashLogoPath));
        $this->assertIsArray($imageSize);
        $this->assertSame('image/webp', $imageSize['mime']);

        $bankMethod = $this->createPaymentMethod($superAdmin, [
            'name' => 'Bank Transfer',
            'payment_type' => 'bank_transfer',
            'account_number' => '1234567890',
            'account_type' => 'Current Account',
            'instructions' => 'Use the account number as reference.',
        ]);
        $this->assertFalse($bankMethod['requires_sender_number']);

        foreach ([
            ['name' => 'Nagad', 'payment_type' => 'nagad'],
            ['name' => 'Other Manual Method', 'payment_type' => 'other'],
        ] as $method) {
            $created = $this->createPaymentMethod($superAdmin, [
                ...$method,
                'account_number' => '01912345678',
                'account_type' => 'Merchant',
            ]);
            $this->assertSame($method['name'], $created['name']);
        }

        $this->patchJson("/api/admin/payment-methods/{$bankMethod['id']}", [
            'name' => 'Bank Transfer Updated',
            'account_number' => '9876543210',
            'instructions' => 'Updated instructions.',
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('payment_method.name', 'Bank Transfer Updated')
            ->assertJsonPath('payment_method.account_number', '9876543210')
            ->assertJsonPath('payment_method.is_active', false);

        $this->getJson('/api/admin/payment-methods')
            ->assertOk()
            ->assertJsonCount(4, 'payment_methods')
            ->assertJsonPath('payment_methods.0.id', $bkashId);

        $this->getJson("/api/admin/payment-methods/{$bkashId}")
            ->assertOk()
            ->assertJsonPath('payment_method.id', $bkashId);

        $replacement = $this->post("/api/admin/payment-methods/{$bkashId}/logo", [
            'logo' => UploadedFile::fake()->image('replacement.jpg', 400, 400),
        ])->assertOk();

        $newLogoPath = (string) PaymentMethod::query()->findOrFail($bkashId)->logo_path;
        $this->assertNotSame($bkashLogoPath, $newLogoPath);
        Storage::disk('public')->assertMissing($bkashLogoPath);
        Storage::disk('public')->assertExists($newLogoPath);
        $this->assertNotSame($bkashUrl, $replacement->json('payment_method.logo_url'));

        $this->deleteJson("/api/admin/payment-methods/{$bkashId}/logo")
            ->assertOk()
            ->assertJsonPath('payment_method.logo_url', null);
        Storage::disk('public')->assertMissing($newLogoPath);
        $this->assertNull(PaymentMethod::query()->findOrFail($bkashId)->logo_path);

        $this->post("/api/admin/payment-methods/{$bkashId}/logo", [
            'logo' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);

        $this->post('/api/admin/payment-methods', [
            'name' => 'Invalid',
            'payment_type' => 'paypal',
            'account_number' => '123',
            'account_type' => 'Personal',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_type']);

        $this->patchJson("/api/admin/payment-methods/{$bkashId}", [
            'payment_type' => 'paypal',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_type']);

        $this->patchJson("/api/admin/payment-methods/{$bkashId}", [
            'instructions' => '',
        ])
            ->assertOk()
            ->assertJsonPath('payment_method.instructions', null);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'payment_method.created',
            'auditable_type' => PaymentMethod::class,
            'auditable_id' => $bkashId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'payment_method.updated',
            'auditable_type' => PaymentMethod::class,
            'auditable_id' => $bankMethod['id'],
        ]);
    }

    public function test_house_admin_can_submit_manual_payment_with_secure_proof_and_history_is_preserved(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));

        $this->getJson('/api/house/payment-methods')->assertUnauthorized();
        $this->getJson('/api/house/payments')->assertUnauthorized();
        $this->getJson('/api/house/payments/1')->assertUnauthorized();
        $this->getJson('/api/house/payments/1/proof')->assertUnauthorized();
        $this->postJson('/api/house/orders/1/payments', [])->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PAY-1', 'Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plainMember = $this->member();
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$plainMember->id}")
            ->assertOk();
        $plan = $this->createOrderPlan($superAdmin);

        $bkash = $this->createPaymentMethod($superAdmin, [
            'name' => 'bKash Personal',
            'payment_type' => 'bkash',
            'account_number' => '01712345678',
            'account_type' => 'Personal',
            'instructions' => 'Send money using the Send Money option.',
        ]);
        $bank = $this->createPaymentMethod($superAdmin, [
            'name' => 'Bank Transfer',
            'payment_type' => 'bank_transfer',
            'account_number' => '1234567890',
            'account_type' => 'Current Account',
        ]);
        $inactive = $this->createPaymentMethod($superAdmin, [
            'name' => 'Old Method',
            'payment_type' => 'other',
            'account_number' => '000000',
            'account_type' => 'Other',
            'is_active' => false,
        ]);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-methods')
            ->assertOk()
            ->assertJsonCount(2, 'payment_methods')
            ->assertJsonPath('payment_methods.0.id', $bkash['id'])
            ->assertJsonPath('payment_methods.0.payment_type_label', 'bKash')
            ->assertJsonPath('payment_methods.1.id', $bank['id'])
            ->assertJsonPath('payment_config.screenshot_required', true)
            ->assertJsonPath('payment_config.screenshot_max_size_kb', 5120)
            ->assertJsonPath('payment_config.screenshot_mime_types', [
                'image/jpeg',
                'image/png',
                'image/webp',
            ]);

        $this->assertNotContains($inactive['id'], array_column(
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->getJson('/api/house/payment-methods')
                ->json('payment_methods'),
            'id',
        ));

        $submitResponse = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bkash['id'],
                'amount' => '1000.00',
                'sender_number' => ' 01712345678 ',
                'transaction_id' => ' txn-abc-123 ',
                'payment_date' => '2027-06-01',
                'note' => 'Paid from personal bKash',
                'status' => 'approved',
                'screenshot' => UploadedFile::fake()->image('proof.png', 400, 300),
            ]);

        $submitResponse
            ->assertCreated()
            ->assertJsonPath('payment.status', 'pending_verification')
            ->assertJsonPath('payment.status_label', 'Pending verification')
            ->assertJsonPath('payment.amount', '1000.00')
            ->assertJsonPath('payment.currency', 'BDT')
            ->assertJsonPath('payment.sender_number', '01712345678')
            ->assertJsonPath('payment.transaction_id', 'TXN-ABC-123')
            ->assertJsonPath('payment.payment_date', '2027-06-01')
            ->assertJsonPath('payment.note', 'Paid from personal bKash')
            ->assertJsonPath('payment.proof_available', true)
            ->assertJsonPath('payment.order.status', 'payment_submitted')
            ->assertJsonPath('payment.order.order_number', fn (string $number): bool => str_starts_with($number, 'SO-'))
            ->assertJsonPath('payment.order.total', '1000.00')
            ->assertJsonPath('payment.payment_method.name', 'bKash Personal')
            ->assertJsonPath('payment.payment_method.payment_type', 'bkash')
            ->assertJsonPath('payment.payment_method.account_number', '01712345678')
            ->assertJsonPath('payment.payment_method.account_type', 'Personal')
            ->assertJsonPath('payment.submitted_by.id', $admin->id);

        $paymentId = (int) $submitResponse->json('payment.id');
        $this->assertSame(
            "/api/house/payments/{$paymentId}/proof",
            $submitResponse->json('payment.proof_url'),
        );

        $payment = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->findOrFail($paymentId);
        $proofPath = (string) $payment->proof_path;
        $this->assertStringStartsWith("payment-proofs/{$house->getKey()}/", $proofPath);
        $this->assertStringEndsWith('.webp', $proofPath);
        $this->assertSame('image/webp', $payment->proof_mime);
        $this->assertGreaterThan(0, $payment->proof_size);
        Storage::disk('local')->assertExists($proofPath);
        Storage::disk('public')->assertMissing($proofPath);
        $proofSize = getimagesizefromstring((string) Storage::disk('local')->get($proofPath));
        $this->assertIsArray($proofSize);
        $this->assertSame('image/webp', $proofSize['mime']);
        $this->assertSame(400, $proofSize[0]);
        $this->assertSame(300, $proofSize[1]);

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'house_id' => (string) $house->getKey(),
            'subscription_order_id' => $orderId,
            'payment_method_id' => $bkash['id'],
            'user_id' => $admin->id,
            'status' => 'pending_verification',
            'amount' => '1000.00',
            'transaction_id' => 'TXN-ABC-123',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'payment_submitted',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'payment.submitted',
            'auditable_type' => PaymentSubmission::class,
            'auditable_id' => $paymentId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.payment_submitted',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payments')
            ->assertOk()
            ->assertJsonCount(1, 'payments')
            ->assertJsonPath('payments.0.id', $paymentId)
            ->assertJsonPath('payments.0.status', 'pending_verification')
            ->assertJsonPath('payments.0.order_id', $orderId)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 20);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments?order_id={$orderId}&status=pending_verification")
            ->assertOk()
            ->assertJsonCount(1, 'payments');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payments?status=not-a-status')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.transaction_id', 'TXN-ABC-123');

        $proofResponse = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->get("/api/house/payments/{$paymentId}/proof");

        $proofResponse
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $streamed = $proofResponse->streamedContent();
        $this->assertIsString($streamed);
        $streamedSize = getimagesizefromstring($streamed);
        $this->assertIsArray($streamedSize);
        $this->assertSame('image/webp', $streamedSize['mime']);

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-methods')
            ->assertForbidden();
        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payments')
            ->assertForbidden();
        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}/proof")
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bkash['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'SECOND-TXN',
                'payment_date' => '2027-06-01',
                'screenshot' => UploadedFile::fake()->image('second-proof.png', 300, 200),
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/payments/{$paymentId}/approve")
            ->assertNotFound();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'status' => 'pending_verification',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'payment_submitted',
        ]);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-methods/{$bkash['id']}", [
                'name' => 'bKash Renamed',
                'account_number' => '01999999999',
                'is_active' => false,
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('payment.payment_method.name', 'bKash Personal')
            ->assertJsonPath('payment.payment_method.account_number', '01712345678')
            ->assertJsonPath('payment.status', 'pending_verification');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-methods')
            ->assertOk()
            ->assertJsonCount(1, 'payment_methods')
            ->assertJsonPath('payment_methods.0.id', $bank['id']);

        $secondHouse = $this->house('HOUSE-PAY-2', 'Other Payment House');
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson('/api/house/payments')
            ->assertOk()
            ->assertJsonCount(0, 'payments');
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertNotFound();
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson("/api/house/payments/{$paymentId}/proof")
            ->assertNotFound();
        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bank['id'],
                'amount' => '1000.00',
                'transaction_id' => 'CROSS-HOUSE',
                'payment_date' => '2027-06-01',
                'screenshot' => UploadedFile::fake()->image('cross-house.png', 200, 200),
            ])
            ->assertNotFound();

        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payments')
            ->assertForbidden();
    }

    public function test_payment_submission_validation_duplicate_transaction_and_inactive_method_are_rejected(): void
    {
        $this->travelTo(Carbon::parse('2027-06-10 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PAY-3', 'Validation Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);

        $bkash = $this->createPaymentMethod($superAdmin, [
            'name' => 'bKash Validation',
            'payment_type' => 'bkash',
            'account_number' => '01712345678',
            'account_type' => 'Personal',
        ]);
        $inactive = $this->createPaymentMethod($superAdmin, [
            'name' => 'Inactive Method',
            'payment_type' => 'bank_transfer',
            'account_number' => '123456',
            'account_type' => 'Current',
            'is_active' => false,
        ]);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $base = [
            'payment_method_id' => $bkash['id'],
            'amount' => '1000.00',
            'sender_number' => '01712345678',
            'transaction_id' => 'VALIDATION-TXN-1',
            'payment_date' => '2027-06-10',
            'screenshot' => UploadedFile::fake()->image('proof.png', 300, 200),
        ];

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'amount' => '999.99',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'payment_method_id' => $inactive['id'],
                'sender_number' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method_id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'sender_number' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sender_number']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...array_diff_key($base, ['screenshot' => true]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['screenshot']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'screenshot' => UploadedFile::fake()->create('proof.txt', 10, 'text/plain'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['screenshot']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'screenshot' => UploadedFile::fake()->createWithContent('broken.png', $this->corruptPng()),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['screenshot']);

        $this->assertDatabaseCount('payment_submissions', 0);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'pending_payment',
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", $base)
            ->assertCreated()
            ->assertJsonPath('payment.status', 'pending_verification')
            ->assertJsonPath('payment.transaction_id', 'VALIDATION-TXN-1');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                ...$base,
                'transaction_id' => 'ANOTHER-TXN',
            ])
            ->assertStatus(409);

        $secondHouse = $this->house('HOUSE-PAY-4', 'Duplicate Tx House');
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);
        $secondOrderId = $this->confirmOrder($secondAdmin, $secondHouse, $plan['id']);

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->post("/api/house/orders/{$secondOrderId}/payments", [
                ...$base,
                'transaction_id' => 'validation-txn-1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['transaction_id']);

        $this->assertDatabaseCount('payment_submissions', 1);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $secondOrderId,
            'status' => 'pending_payment',
        ]);

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->post("/api/house/orders/{$secondOrderId}/payments", [
                ...$base,
                'transaction_id' => 'validation-txn-2',
            ])
            ->assertCreated()
            ->assertJsonPath('payment.transaction_id', 'VALIDATION-TXN-2');
    }

    public function test_screenshot_requirement_and_size_are_configurable(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PAY-5', 'Optional Proof House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $bank = $this->createPaymentMethod($superAdmin, [
            'name' => 'Bank Transfer',
            'payment_type' => 'bank_transfer',
            'account_number' => '5555555555',
            'account_type' => 'Savings',
        ]);

        config([
            'billing.payment_screenshot_required' => false,
            'billing.payment_proof_max_size_kb' => 100,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-methods')
            ->assertOk()
            ->assertJsonPath('payment_config.screenshot_required', false)
            ->assertJsonPath('payment_config.screenshot_max_size_kb', 100);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bank['id'],
                'amount' => '1000.00',
                'transaction_id' => 'NO-PROOF-TXN',
                'payment_date' => '2027-06-20',
                'screenshot' => UploadedFile::fake()->image('large.png', 300, 200)->size(101),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['screenshot']);

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bank['id'],
                'amount' => '1000.00',
                'transaction_id' => 'NO-PROOF-TXN',
                'payment_date' => '2027-06-20',
            ])
            ->assertCreated()
            ->assertJsonPath('payment.status', 'pending_verification')
            ->assertJsonPath('payment.sender_number', null)
            ->assertJsonPath('payment.proof_available', false)
            ->assertJsonPath('payment.proof_url', null);

        $paymentId = (int) $response->json('payment.id');
        $this->assertNull(PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->findOrFail($paymentId)->proof_path);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->get("/api/house/payments/{$paymentId}/proof")
            ->assertNotFound();
    }

    public function test_expired_and_overdue_orders_reject_payment_and_remain_expired(): void
    {
        $this->travelTo(Carbon::parse('2027-07-01 09:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PAY-6', 'Expired Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $bkash = $this->createPaymentMethod($superAdmin, [
            'name' => 'bKash Expiry',
            'payment_type' => 'bkash',
            'account_number' => '01712345678',
            'account_type' => 'Personal',
        ]);

        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $this->travelTo(Carbon::parse('2027-07-02 09:00:01'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bkash['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'EXPIRED-TXN-1',
                'payment_date' => '2027-07-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Expired orders cannot accept payment.');

        $this->assertDatabaseCount('payment_submissions', 0);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'subscription_order.expired',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
    }

    public function test_payment_submissions_are_immutable_permanent_records(): void
    {
        $this->travelTo(Carbon::parse('2027-07-10 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-PAY-7', 'Immutable Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $bkash = $this->createPaymentMethod($superAdmin, [
            'name' => 'bKash Immutable',
            'payment_type' => 'bkash',
            'account_number' => '01712345678',
            'account_type' => 'Personal',
        ]);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $paymentId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $bkash['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'IMMUTABLE-TXN',
                'payment_date' => '2027-07-10',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertCreated()
            ->json('payment.id');

        $this->withHouseContext($house, function () use ($paymentId): void {
            $payment = PaymentSubmission::query()->findOrFail($paymentId);

            $payment->amount = '1.00';

            try {
                $payment->save();
                $this->fail('Payment financial fields should be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $payment->refresh();
            $this->assertSame('1000.00', $payment->amount);

            $payment->transaction_id = 'CHANGED-TXN';

            try {
                $payment->save();
                $this->fail('Payment transaction IDs should be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $payment->refresh();

            try {
                $payment->delete();
                $this->fail('Payment submissions should never be deletable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
            }

            $payment->status = PaymentStatus::Approved;
            $payment->save();
            $payment->refresh();
            $this->assertSame(PaymentStatus::Approved, $payment->status);

            $payment->status = PaymentStatus::Rejected;

            try {
                $payment->save();
                $this->fail('Terminal payment statuses should not transition.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be modified', $exception->getMessage());
            }
        });

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'transaction_id' => 'IMMUTABLE-TXN',
        ]);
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function createPaymentMethod(User $superAdmin, array $overrides = []): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-methods', [
                'name' => 'bKash',
                'payment_type' => 'bkash',
                'account_number' => '01712345678',
                'account_type' => 'Personal',
                'instructions' => 'Send money and submit the transaction ID.',
                'is_active' => true,
                ...$overrides,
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

    private function corruptPng(): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data))
                .$type
                .$data
                .pack('N', crc32($type.$data));
        };

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', 'not image data')
            .$chunk('IEND', '');
    }
}
