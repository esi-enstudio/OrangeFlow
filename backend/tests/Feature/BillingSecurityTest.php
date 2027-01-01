<?php

namespace Tests\Feature;

use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class BillingSecurityTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
    }

    public function test_csrf_cors_and_session_security_settings_remain_enforced(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $apiMiddleware = app('router')->getMiddlewareGroups()['api'];

        $this->assertContains(EnsureFrontendRequestsAreStateful::class, $apiMiddleware);
        $this->assertSame(ValidateCsrfToken::class, config('sanctum.middleware.validate_csrf_token'));
        $this->assertContains('localhost:3000', config('sanctum.stateful'));
        $this->assertSame(['http://localhost:3000'], config('cors.allowed_origins'));
        $this->assertTrue((bool) config('cors.supports_credentials'));
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
    }

    public function test_guests_cannot_access_billing_or_admin_endpoints(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        foreach ([
            '/api/house/orders',
            '/api/house/orders/1',
            '/api/house/payments',
            '/api/house/payments/1',
            '/api/house/payments/1/proof',
            '/api/house/invoices',
            '/api/house/invoices/1',
            '/api/house/invoices/1/pdf',
            '/api/house/subscription',
            '/api/house/features/reports',
            '/api/house/renewals',
            '/api/admin/payments',
            '/api/admin/payments/1',
            '/api/admin/payments/1/proof',
        ] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $this->postJson('/api/admin/payments/1/approve')->assertUnauthorized();
        $this->postJson('/api/admin/payments/1/reject', ['rejection_reason' => 'No'])
            ->assertUnauthorized();
        $this->postJson('/api/house/orders/1/cancel')->assertUnauthorized();
        $this->postJson('/api/house/orders/1/payments', [])->assertUnauthorized();
    }

    public function test_unauthorized_roles_cannot_touch_billing_resources(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $member = $this->member();
        $house = $this->house('HOUSE-SEC-1', 'Security House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        // A member without House permissions cannot read or change billing data.
        foreach ([
            '/api/house/orders',
            "/api/house/orders/{$orderId}",
            '/api/house/payments',
            "/api/house/payments/{$paymentId}",
            "/api/house/payments/{$paymentId}/proof",
            '/api/house/invoices',
            '/api/house/subscription',
            '/api/house/renewals',
        ] as $url) {
            $this->actingAs($member)
                ->withSession(['active_house_id' => $house->getKey()])
                ->getJson($url)
                ->assertForbidden();
        }

        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertForbidden();
        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/admin/payments')
            ->assertForbidden();
        $this->actingAs($member)
            ->getJson("/api/admin/payments/{$paymentId}/proof")
            ->assertForbidden();
        $this->actingAs($member)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertForbidden();
    }

    public function test_injection_and_xss_payloads_are_stored_as_data_and_never_change_queries(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SEC-2', 'Injection House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $note = '"><script>alert("xss")</script> \'; DROP TABLE payment_submissions; --';
        $txn = "XSS' OR 1=1 --";

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $method['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => $txn,
                'payment_date' => '2027-09-01',
                'note' => $note,
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertCreated()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('payment.note', $note);

        $paymentId = (int) $response->json('payment.id');

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'transaction_id' => $txn,
            'note' => $note,
        ]);

        // Query filters validate and never interpolate raw input into SQL.
        foreach ([
            '/api/house/payments?status='.urlencode("pending_verification' OR '1'='1"),
            '/api/house/payments?order_id='.urlencode('1 OR 1=1'),
            '/api/house/orders?status='.urlencode("paid' OR '1'='1"),
        ] as $url) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->getJson($url)
                ->assertUnprocessable();
        }

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/payments?transaction_id='.urlencode("zzz' OR 1=1 --"))
            ->assertOk()
            ->assertJsonCount(0, 'payments');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payments/'.$paymentId)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('payment.note', $note)
            ->assertJsonPath('payment.transaction_id', $txn);

        $this->assertSame(
            1,
            PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count(),
        );
    }

    public function test_payment_proof_uploads_are_reencoded_with_random_names_and_disguised_files_are_rejected(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SEC-3', 'Upload House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        $payload = fn (array $overrides = []): array => [
            'payment_method_id' => $method['id'],
            'amount' => '1000.00',
            'sender_number' => '01712345678',
            'transaction_id' => 'UPLOAD-'.uniqid(),
            'payment_date' => '2027-09-01',
            ...$overrides,
        ];

        $rejectedFiles = [
            UploadedFile::fake()->createWithContent('shell.png', '<?php system("id"); ?>'),
            UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
            UploadedFile::fake()->image('shell.php', 200, 200),
            UploadedFile::fake()->image('wide.png', 5000, 100),
        ];

        foreach ($rejectedFiles as $file) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->post("/api/house/orders/{$orderId}/payments", $payload([
                    'screenshot' => $file,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['screenshot']);
        }

        $this->assertDatabaseCount('payment_submissions', 0);

        $created = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", $payload([
                'transaction_id' => 'UPLOAD-ORIGINAL-NAME',
                'screenshot' => UploadedFile::fake()->image('my-original-proof.png', 240, 160),
            ]))
            ->assertCreated();

        $paymentId = (int) $created->json('payment.id');
        $proofPath = (string) PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($paymentId)
            ->value('proof_path');

        $this->assertMatchesRegularExpression(
            '#^payment-proofs/'.preg_quote((string) $house->getKey(), '#').'/[0-9a-f-]{36}\.webp$#',
            $proofPath,
        );
        $this->assertStringNotContainsString('original', $proofPath);
        $this->assertStringNotContainsString('..', $proofPath);

        Storage::disk('local')->assertExists($proofPath);
        Storage::disk('public')->assertMissing($proofPath);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $contents = (string) Storage::disk('local')->get($proofPath);
        $image = getimagesizefromstring($contents);
        $this->assertIsArray($image);
        $this->assertSame('image/webp', $image['mime']);
        $this->assertSame(240, $image[0]);
        $this->assertSame(160, $image[1]);

        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentId,
            'proof_mime' => 'image/webp',
        ]);
    }

    public function test_sensitive_billing_responses_hide_private_paths_and_credentials(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SEC-4', 'Exposure House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, $method['id']);

        $proofPath = (string) PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereKey($paymentId)
            ->value('proof_path');

        $houseDetail = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonMissingPath('payment.proof_path')
            ->assertJsonMissingPath('payment.proof_mime')
            ->assertJsonMissingPath('payment.proof_size')
            ->assertJsonMissingPath('payment.payment_method_snapshot');

        $this->assertStringNotContainsString($proofPath, (string) $houseDetail->getContent());
        $this->assertStringNotContainsString('password', (string) $houseDetail->getContent());
        $this->assertStringNotContainsString('remember_token', (string) $houseDetail->getContent());

        $adminDetail = $this->actingAs($superAdmin)
            ->getJson("/api/admin/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonMissingPath('payment.proof_path');

        $this->assertStringNotContainsString($proofPath, (string) $adminDetail->getContent());

        $proof = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->get("/api/house/payments/{$paymentId}/proof")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cacheControl = (string) $proof->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $streamed = $proof->streamedContent();
        $this->assertIsString($streamed);
        $size = getimagesizefromstring($streamed);
        $this->assertIsArray($size);
        $this->assertSame('image/webp', $size['mime']);
        Storage::disk('public')->assertMissing($proofPath);

        foreach (['/api/auth/session', '/api/auth/user'] as $url) {
            $payload = $this->actingAs($admin)->getJson($url)->assertOk();
            $content = (string) $payload->getContent();
            $this->assertStringNotContainsString('password', $content);
            $this->assertStringNotContainsString('remember_token', $content);
        }
    }

    public function test_sensitive_billing_endpoints_are_rate_limited(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-SEC-5', 'Rate Limit House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, $plan['id']);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->postJson("/api/house/orders/{$orderId}/payments", [])
                ->assertUnprocessable();
        }

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/payments", [])
            ->assertStatus(429);

        $this->assertDatabaseCount('payment_submissions', 0);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->actingAs($superAdmin)
                ->postJson('/api/admin/payments/999999/approve')
                ->assertNotFound();
        }

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/payments/999999/approve')
            ->assertStatus(429);
    }
}
