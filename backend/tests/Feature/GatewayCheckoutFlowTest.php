<?php

namespace Tests\Feature;

use App\Models\GatewayCheckout;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class GatewayCheckoutFlowTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
    }

    public function test_sslcommerz_checkout_callback_verifies_server_side_and_activates_subscription(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-FLOW', 'Gateway Flow House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $gateway = $this->createGateway($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);

        $reference = null;
        $validationStatus = 'VALID';

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'session-123',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/gwprocess/checkout/session-123',
            ], 200),
            'https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => function (HttpClientRequest $request) use (&$reference, &$validationStatus) {
                return Http::response([
                    'status' => $validationStatus,
                    'tran_id' => $reference,
                    'val_id' => $request['val_id'] ?? null,
                    'bank_tran_id' => 'BANK-123',
                    'amount' => '1000.00',
                    'currency' => 'BDT',
                ], 200);
            },
        ]);

        $init = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertCreated()
            ->assertJsonPath('checkout.status', 'pending')
            ->assertJsonPath('checkout.amount', '1000.00')
            ->assertJsonPath('checkout.currency', 'BDT')
            ->assertJsonPath('checkout.attempt_number', 1)
            ->assertJsonPath('checkout.gateway.id', $gateway['id'])
            ->assertJsonPath('redirect_url', 'https://sandbox.sslcommerz.com/gwprocess/checkout/session-123');

        $reference = (string) $init->json('checkout.reference');
        $this->assertStringStartsWith('GWC-', $reference);

        $checkout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('pending', $checkout->statusEnum()->value);
        $this->assertSame('session-123', $checkout->gateway_session_id);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gateway_checkout.initiated']);

        $otherHouse = $this->house('HOUSE-GW-OTHER', 'Other House');
        $otherAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $otherHouse, $otherAdmin);

        $this->actingAs($otherAdmin)
            ->withSession(['active_house_id' => $otherHouse->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertNotFound();

        // A client-side "success" callback without a verifiable val_id must not approve.
        $pendingResponse = $this->postJson('/api/payments/gateway/sslcommerz/callback', [
            'status' => 'VALID',
            'tran_id' => $reference,
            'amount' => '1000.00',
            'currency' => 'BDT',
        ])->assertRedirect();

        $this->assertStringContainsString('gateway=pending', (string) $pendingResponse->headers->get('Location'));
        $this->assertDatabaseCount('payment_submissions', 0);
        $this->assertSame('pending_payment', SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId)->status->value);

        $successResponse = $this->postJson('/api/payments/gateway/sslcommerz/callback', [
            'status' => 'VALID',
            'tran_id' => $reference,
            'val_id' => 'val-ok-123',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ])->assertRedirect();

        $location = (string) $successResponse->headers->get('Location');
        $this->assertStringContainsString('/billing/payments?', $location);
        $this->assertStringContainsString('gateway=success', $location);
        $this->assertStringContainsString('order=', $location);

        $order = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId);
        $this->assertSame('paid', $order->status->value);

        $payment = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('gateway', $payment->channel);
        $this->assertNull($payment->payment_method_id);
        $this->assertSame((int) $gateway['id'], (int) $payment->payment_gateway_id);
        $this->assertSame('BANK-123', $payment->transaction_id);
        $this->assertSame('approved', $payment->status->value);
        $this->assertNull($payment->verified_by);

        $checkout->refresh();
        $this->assertSame('succeeded', $checkout->statusEnum()->value);
        $this->assertSame($payment->id, $checkout->payment_submission_id);
        $this->assertSame('BANK-123', $checkout->gateway_transaction_id);

        $subscription = $this->withHouseContext($house, fn () => Subscription::query()->firstOrFail());
        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertNotNull($subscription->end_date);

        $this->assertSame(1, Invoice::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertDatabaseHas('activity_logs', ['event' => 'gateway_checkout.succeeded']);
        $approvedLog = DB::table('activity_logs')->where('event', 'payment.approved')->first();
        $this->assertNotNull($approvedLog);
        $approvedValues = json_decode((string) $approvedLog->new_values, true);
        $this->assertSame('gateway', $approvedValues['verification_source']);
        $this->assertSame('gateway', $approvedValues['channel']);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.approved']);

        $paymentCount = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count();
        $invoiceCount = Invoice::query()->withoutGlobalScope(HouseScope::class)->count();

        $duplicate = $this->postJson('/api/payments/gateway/sslcommerz/callback', [
            'status' => 'VALID',
            'tran_id' => $reference,
            'val_id' => 'val-ok-123',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ])->assertRedirect();

        $this->assertStringContainsString('gateway=success', (string) $duplicate->headers->get('Location'));
        $this->assertSame($paymentCount, PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertSame($invoiceCount, Invoice::query()->withoutGlobalScope(HouseScope::class)->count());
    }

    public function test_failed_gateway_payment_is_stored_notified_and_retried_until_limit(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-FAIL', 'Gateway Fail House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $gateway = $this->createGateway($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);

        $reference = null;

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'session-fail',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/gwprocess/checkout/session-fail',
            ], 200),
            'https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => function (HttpClientRequest $request) use (&$reference) {
                return Http::response([
                    'status' => 'INVALID_TRANSACTION',
                    'tran_id' => $reference,
                    'val_id' => $request['val_id'] ?? null,
                    'amount' => '1000.00',
                    'currency' => 'BDT',
                ], 200);
            },
        ]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $init = $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                    'payment_gateway_id' => $gateway['id'],
                ])
                ->assertCreated()
                ->assertJsonPath('checkout.attempt_number', $attempt);

            $reference = (string) $init->json('checkout.reference');

            $callback = $this->postJson('/api/payments/gateway/sslcommerz/callback', [
                'status' => 'VALID',
                'tran_id' => $reference,
                'val_id' => 'val-fail-'.$attempt,
                'amount' => '1000.00',
                'currency' => 'BDT',
            ])->assertRedirect();

            $this->assertStringContainsString('gateway=failed', (string) $callback->headers->get('Location'));
        }

        $checkouts = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->orderBy('id')->get();
        $this->assertCount(3, $checkouts);
        $this->assertTrue($checkouts->every(fn (GatewayCheckout $checkout): bool => $checkout->statusEnum()->value === 'failed'));
        $this->assertNotNull($checkouts->first()->failure_reason);
        $this->assertNotNull($checkouts->first()->failed_at);

        $order = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId);
        $this->assertSame('pending_payment', $order->status->value);
        $this->assertDatabaseCount('payment_submissions', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertSame(0, \App\Models\Subscription::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.failed']);
        $this->assertSame(3, DB::table('activity_logs')->where('event', 'gateway_checkout.failed')->count());

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Maximum payment attempts reached for this order.');

        $this->assertStringNotContainsString('testbox@ssl', (string) json_encode($checkouts->first()->response_payload));
    }

    public function test_checkout_rejects_inactive_gateway_and_records_initialization_failure(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-INIT', 'Gateway Init House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $inactive = $this->createGateway($superAdmin, ['name' => 'Inactive SSLCommerz', 'is_active' => false]);
        $active = $this->createGateway($superAdmin, ['name' => 'Active SSLCommerz', 'is_active' => true]);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $inactive['id'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment gateway is not active.');

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'FAILED'], 500),
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $active['id'],
            ])
            ->assertStatus(502)
            ->assertJsonPath('message', 'Unable to start the gateway checkout. Please try again.');

        $checkout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('failed', $checkout->statusEnum()->value);
        $this->assertNotNull($checkout->failure_reason);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gateway_checkout.failed']);
        $this->assertSame('pending_payment', SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId)->status->value);
    }
}
