<?php

namespace Tests\Feature;

use App\Models\GatewayCheckout;
use App\Models\GatewayWebhookEvent;
use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class GatewayWebhookTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
    }

    public function test_signed_webhook_verifies_duplicate_safe_processing_and_rejects_bad_signatures(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-WH', 'Webhook House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $gateway = $this->createGateway($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);

        $reference = null;

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'session-wh',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/gwprocess/checkout/session-wh',
            ], 200),
            'https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => function (HttpClientRequest $request) use (&$reference) {
                return Http::response([
                    'status' => 'VALID',
                    'tran_id' => $reference,
                    'val_id' => $request['val_id'] ?? null,
                    'bank_tran_id' => 'BANK-WH-1',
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
            ->assertCreated();

        $reference = (string) $init->json('checkout.reference');

        $payload = [
            'status' => 'VALID',
            'tran_id' => $reference,
            'val_id' => 'val-wh-1',
            'amount' => '1000.00',
            'currency' => 'BDT',
            'bank_tran_id' => 'BANK-WH-1',
            'card_no' => '4111111111111111',
        ];

        $badSignature = $this->signedIpn($payload);
        $badSignature['verify_sign'] = str_repeat('0', 32);
        $badSignature['verify_sign_sha2'] = str_repeat('0', 64);

        $this->post('/api/payments/gateway/sslcommerz/webhook', $badSignature)
            ->assertForbidden()
            ->assertJsonPath('message', 'Invalid webhook signature.');

        $this->assertDatabaseCount('gateway_webhook_events', 0);
        $this->assertDatabaseCount('payment_submissions', 0);
        $this->assertSame('pending_payment', SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId)->status->value);

        $signed = $this->signedIpn($payload);

        $this->post('/api/payments/gateway/sslcommerz/webhook', $signed)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $order = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($orderId);
        $this->assertSame('paid', $order->status->value);

        $payment = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('gateway', $payment->channel);
        $this->assertSame('BANK-WH-1', $payment->transaction_id);
        $this->assertSame('approved', $payment->status->value);

        $checkout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('succeeded', $checkout->statusEnum()->value);
        $this->assertSame($payment->id, $checkout->payment_submission_id);

        $subscription = $this->withHouseContext($house, fn () => Subscription::query()->firstOrFail());
        $this->assertSame('active', $subscription->statusEnum()->value);

        $event = GatewayWebhookEvent::query()->firstOrFail();
        $this->assertSame('processed', $event->status);
        $this->assertSame('payment.success', $event->event_type);
        $this->assertStringNotContainsString('4111111111111111', (string) json_encode($event->payload));
        $this->assertArrayNotHasKey('card_no', $event->payload);

        $paymentCount = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count();
        $invoiceCount = Invoice::query()->withoutGlobalScope(HouseScope::class)->count();
        $checkoutCount = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->count();

        $this->post('/api/payments/gateway/sslcommerz/webhook', $signed)
            ->assertOk()
            ->assertJsonPath('status', 'ignored')
            ->assertJsonPath('reason', 'duplicate');

        $this->assertSame($paymentCount, PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertSame($invoiceCount, Invoice::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertSame($checkoutCount, GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->count());
        $this->assertDatabaseCount('gateway_webhook_events', 1);

        $unknown = $this->signedIpn([
            'status' => 'VALID',
            'tran_id' => 'GWC-UNKNOWN-REFERENCE',
            'val_id' => 'val-unknown',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ]);

        $this->post('/api/payments/gateway/sslcommerz/webhook', $unknown)
            ->assertOk()
            ->assertJsonPath('status', 'ignored');

        $this->assertDatabaseCount('gateway_webhook_events', 2);
        $this->assertDatabaseHas('gateway_webhook_events', ['status' => 'ignored']);
    }

    public function test_failed_renewal_webhook_applies_grace_without_extending_subscription(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-GRACE', 'Grace House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $gateway = $this->createGateway($superAdmin);

        $initialOrderId = $this->confirmOrder($admin, $house, (int) $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $initialOrderId, (int) $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $subscription = $this->withHouseContext($house, fn () => Subscription::query()->firstOrFail());
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));

        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-09-30 10:00:00'));

        $renewalOrderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/subscriptions/{$subscription->id}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $reference = null;

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'session-grace',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/gwprocess/checkout/session-grace',
            ], 200),
        ]);

        $init = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$renewalOrderId}/gateway-checkout", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertCreated();

        $reference = (string) $init->json('checkout.reference');

        $failed = $this->signedIpn([
            'status' => 'FAILED',
            'tran_id' => $reference,
            'amount' => '1000.00',
            'currency' => 'BDT',
        ]);

        $this->post('/api/payments/gateway/sslcommerz/webhook', $failed)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $checkout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('failed', $checkout->statusEnum()->value);
        $this->assertStringContainsString('FAILED', (string) $checkout->failure_reason);

        $renewalOrder = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)->findOrFail($renewalOrderId);
        $this->assertSame('pending_payment', $renewalOrder->status->value);
        $this->assertDatabaseCount('payment_submissions', 1);
        $this->assertDatabaseCount('subscription_renewals', 0);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.failed']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gateway_checkout.failed']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'subscription.grace_applied']);

        $subscription->refresh();
        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-03', $subscription->grace_ends_at?->format('Y-m-d'));

        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-10-02 09:00:00'));
        $subscription->refresh();
        $this->assertTrue($subscription->hasAccess());
        $this->artisan('subscriptions:expire')->assertSuccessful();
        $this->withHouseContext($house, function () use ($subscription): void {
            $fresh = Subscription::query()->findOrFail($subscription->id);
            $this->assertSame('active', $fresh->statusEnum()->value);
            $this->assertSame('2027-09-30', $fresh->end_date?->format('Y-m-d'));
        });

        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-10-04 09:00:00'));
        $subscription->refresh();
        $this->assertFalse($subscription->hasAccess());
        $this->artisan('subscriptions:expire')->assertSuccessful();
        $this->withHouseContext($house, function () use ($subscription): void {
            $fresh = Subscription::query()->findOrFail($subscription->id);
            $this->assertSame('expired', $fresh->statusEnum()->value);
            $this->assertSame('2027-09-30', $fresh->end_date?->format('Y-m-d'));
        });
    }

    /**
     * Build a valid SSLCommerz IPN payload and signature for the test store.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function signedIpn(array $fields, string $storePassword = 'testbox@ssl'): array
    {
        $signableKeys = ['status', 'tran_id', 'val_id', 'amount', 'currency', 'bank_tran_id'];
        $verifyKey = implode(',', array_values(array_filter(
            $signableKeys,
            static fn (string $key): bool => array_key_exists($key, $fields) && $fields[$key] !== '',
        )));

        $data = [];

        foreach ($signableKeys as $key) {
            if (array_key_exists($key, $fields) && $fields[$key] !== '') {
                $data[$key] = (string) $fields[$key];
            }
        }

        $data['store_passwd'] = md5($storePassword);
        ksort($data);

        $parts = [];
        foreach ($data as $key => $value) {
            $parts[] = $key.'='.$value;
        }

        $hashString = implode('&', $parts);

        return array_merge($fields, [
            'verify_key' => $verifyKey,
            'verify_sign' => md5($hashString),
            'verify_sign_sha2' => hash('sha256', $hashString),
        ]);
    }
}
