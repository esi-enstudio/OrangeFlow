<?php

namespace Tests\Feature;

use App\Models\GatewayCheckout;
use App\Models\GatewayPaymentToken;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\SubscriptionAutoRenewal;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithBilling;
use Tests\Support\FakeRecurringGatewayDriver;
use Tests\TestCase;

class AutoRenewalTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
        FakeRecurringGatewayDriver::reset();
        config([
            'billing.gateways.drivers' => config('billing.gateways.drivers') + [
                'fake_recurring' => FakeRecurringGatewayDriver::class,
            ],
            'billing.gateways.auto_renewal_retry_delays' => [1, 3, 7],
            'billing.gateways.auto_renewal_max_attempts' => 3,
            'billing.gateways.grace_period_days' => 3,
        ]);
    }

    protected function tearDown(): void
    {
        FakeRecurringGatewayDriver::reset();
        parent::tearDown();
    }

    public function test_saved_token_recurring_charge_renews_subscription_and_syncs_schedule(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-AR-1', 'Auto Renew House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        [$gateway, $subscription, $token] = $this->activateWithFakeGateway($superAdmin, $house, $admin);

        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame('tok_saved_123', $token->token);
        $this->assertSame('tok_saved_123', $token->fresh()->token);
        $this->assertStringNotContainsString('tok_saved_123', (string) DB::table('gateway_payment_tokens')->where('id', $token->id)->value('token'));

        $enable = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertOk()
            ->assertJsonPath('auto_renewal.is_enabled', true)
            ->assertJsonPath('auto_renewal.next_charge_at', '2027-09-30')
            ->assertJsonPath('auto_renewal.attempt_count', 0)
            ->assertJsonPath('auto_renewal.supports_recurring', true)
            ->assertJsonPath('auto_renewal.gateway.id', $gateway['id'])
            ->assertJsonPath('auto_renewal.token.id', $token->id);

        $this->assertNotEmpty($enable->json('auto_renewal'));
        $this->assertDatabaseHas('activity_logs', ['event' => 'auto_renewal.enabled']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->id}/auto-renewal")
            ->assertOk()
            ->assertJsonPath('auto_renewal.is_enabled', true)
            ->assertJsonPath('gateways.0.id', $gateway['id'])
            ->assertJsonPath('gateways.0.has_saved_token', true)
            ->assertJsonCount(1, 'gateways');

        $this->travelTo(Carbon::parse('2027-09-30 10:00:00'));

        $this->artisan('billing:auto-renew')
            ->expectsOutput('Processed 1 automatic renewal(s): 1 succeeded, 0 failed.')
            ->assertSuccessful();

        $subscription->refresh();
        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertSame('2027-10-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertNull($subscription->grace_ends_at);

        $this->assertSame(1, SubscriptionRenewal::query()->withoutGlobalScope(HouseScope::class)->count());
        $renewal = SubscriptionRenewal::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertSame('extension', $renewal->renewal_type);
        $this->assertSame('2027-10-01', $renewal->new_start_date?->format('Y-m-d'));
        $this->assertSame('2027-10-30', $renewal->new_end_date?->format('Y-m-d'));

        $renewalOrder = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)
            ->where('order_type', SubscriptionOrder::TYPE_RENEWAL)
            ->firstOrFail();
        $this->assertSame('paid', $renewalOrder->status->value);

        $payment = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class)
            ->where('subscription_order_id', $renewalOrder->id)
            ->firstOrFail();
        $this->assertSame('gateway', $payment->channel);
        $this->assertSame('approved', $payment->status->value);

        $checkout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)
            ->where('subscription_order_id', $renewalOrder->id)
            ->firstOrFail();
        $this->assertSame('succeeded', $checkout->statusEnum()->value);
        $this->assertSame('auto_renewal', $checkout->request_payload['source'] ?? null);

        $schedule = SubscriptionAutoRenewal::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertTrue($schedule->is_enabled);
        $this->assertSame('2027-10-30', $schedule->next_charge_at?->format('Y-m-d'));
        $this->assertSame(0, $schedule->attempt_count);
        $this->assertNull($schedule->last_failure_reason);

        $this->assertDatabaseHas('activity_logs', ['event' => 'auto_renewal.succeeded']);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'subscription.renewed']);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.approved']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->deleteJson("/api/house/subscriptions/{$subscription->id}/auto-renewal")
            ->assertOk()
            ->assertJsonPath('auto_renewal.is_enabled', false)
            ->assertJsonPath('auto_renewal.next_charge_at', null);

        $this->assertDatabaseHas('activity_logs', ['event' => 'auto_renewal.disabled']);
    }

    public function test_recurring_capability_and_token_and_permissions_are_enforced(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-AR-2', 'Auto Renew Guard House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plainMember = $this->member();
        $this->attachMember($superAdmin, $house, $plainMember);

        $plan = $this->createBillingPlan($superAdmin);
        $method = $this->createPaymentMethod($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);
        $paymentId = $this->submitPayment($admin, $house, $orderId, (int) $method['id']);
        $this->approvePayment($superAdmin, $paymentId);

        $subscription = $this->withHouseContext($house, fn () => Subscription::query()->firstOrFail());

        $sslcommerz = $this->createGateway($superAdmin, ['name' => 'SSLCommerz', 'is_active' => true]);
        $fake = $this->createGateway($superAdmin, [
            'name' => 'Fake Recurring',
            'driver' => 'fake_recurring',
            'credentials' => ['api_key' => 'fake-secret'],
            'is_active' => true,
        ]);

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $fake['id'],
            ])
            ->assertForbidden();

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->id}/auto-renewal")
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $sslcommerz['id'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This payment gateway does not support recurring payments.');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $fake['id'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'No saved recurring payment token is available for this gateway.');

        $otherHouse = $this->house('HOUSE-AR-OTHER', 'Other House');
        $otherAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $otherHouse, $otherAdmin);

        $this->actingAs($otherAdmin)
            ->withSession(['active_house_id' => $otherHouse->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $fake['id'],
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/subscriptions/{$subscription->id}/auto-renewal")
            ->assertOk()
            ->assertJsonPath('auto_renewal', null)
            ->assertJsonPath('gateways.0.id', $fake['id']);
    }

    public function test_auto_renewal_failure_notifies_applies_capped_grace_and_retries_until_paused(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-AR-3', 'Auto Renew Fail House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        [$gateway, $subscription] = $this->activateWithFakeGateway($superAdmin, $house, $admin);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertOk();

        FakeRecurringGatewayDriver::$chargeFailure = 'Insufficient balance';

        // Attempt 1 on the end date: retry after 1 day.
        $this->travelTo(Carbon::parse('2027-09-30 10:00:00'));
        $this->artisan('billing:auto-renew')
            ->expectsOutput('Processed 1 automatic renewal(s): 0 succeeded, 1 failed.')
            ->assertSuccessful();

        $schedule = SubscriptionAutoRenewal::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertTrue($schedule->is_enabled);
        $this->assertSame(1, $schedule->attempt_count);
        $this->assertSame('2027-10-01', $schedule->next_charge_at?->format('Y-m-d'));
        $this->assertSame('Insufficient balance', $schedule->last_failure_reason);
        $this->assertNotNull($schedule->last_attempt_at);

        $subscription->refresh();
        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-03', $subscription->grace_ends_at?->format('Y-m-d'));

        $failedOrder = SubscriptionOrder::query()->withoutGlobalScope(HouseScope::class)
            ->where('order_type', SubscriptionOrder::TYPE_RENEWAL)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame('cancelled', $failedOrder->status->value);
        $this->assertDatabaseCount('payment_submissions', 1);
        $this->assertDatabaseCount('subscription_renewals', 0);
        $this->assertDatabaseHas('notification_deliveries', ['notification_type' => 'payment.failed']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'auto_renewal.failed']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gateway_checkout.failed']);

        $failedCheckout = GatewayCheckout::query()->withoutGlobalScope(HouseScope::class)
            ->where('subscription_order_id', $failedOrder->id)
            ->firstOrFail();
        $this->assertSame('failed', $failedCheckout->statusEnum()->value);
        $this->assertSame('Insufficient balance', $failedCheckout->failure_reason);

        // Attempt 2 one day later: retry after 3 days; grace stays capped.
        $this->travelTo(Carbon::parse('2027-10-01 10:00:00'));
        $this->artisan('billing:auto-renew')->assertSuccessful();

        $schedule->refresh();
        $this->assertTrue($schedule->is_enabled);
        $this->assertSame(2, $schedule->attempt_count);
        $this->assertSame('2027-10-04', $schedule->next_charge_at?->format('Y-m-d'));

        $subscription->refresh();
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-03', $subscription->grace_ends_at?->format('Y-m-d'));
        $this->assertTrue($subscription->hasAccess());

        // Attempt 3 reaches max attempts and pauses the schedule.
        $this->travelTo(Carbon::parse('2027-10-04 10:00:00'));
        $this->artisan('billing:auto-renew')->assertSuccessful();

        $schedule->refresh();
        $this->assertFalse($schedule->is_enabled);
        $this->assertNull($schedule->next_charge_at);
        $this->assertSame(3, $schedule->attempt_count);
        $this->assertSame('Insufficient balance', $schedule->last_failure_reason);

        $subscription->refresh();
        $this->assertSame('2027-09-30', $subscription->end_date?->format('Y-m-d'));
        $this->assertSame('2027-10-03', $subscription->grace_ends_at?->format('Y-m-d'));

        $this->travelTo(Carbon::parse('2027-10-05 10:00:00'));
        $this->artisan('billing:auto-renew')
            ->expectsOutput('Processed 0 automatic renewal(s): 0 succeeded, 0 failed.')
            ->assertSuccessful();

        $this->assertSame(3, SubscriptionAutoRenewal::query()->withoutGlobalScope(HouseScope::class)->firstOrFail()->attempt_count);
    }

    public function test_reenabling_a_paused_schedule_starts_a_fresh_attempt_cycle(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-AR-5', 'Auto Renew Re-enable House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        [$gateway, $subscription] = $this->activateWithFakeGateway($superAdmin, $house, $admin);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertOk();

        $this->withHouseContext($house, function (): void {
            $schedule = SubscriptionAutoRenewal::query()->firstOrFail();
            $schedule->attempt_count = 3;
            $schedule->is_enabled = false;
            $schedule->next_charge_at = null;
            $schedule->last_failure_reason = 'Insufficient balance';
            $schedule->save();
        });

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertOk()
            ->assertJsonPath('auto_renewal.is_enabled', true)
            ->assertJsonPath('auto_renewal.attempt_count', 0)
            ->assertJsonPath('auto_renewal.next_charge_at', '2027-09-30')
            ->assertJsonPath('auto_renewal.last_failure_reason', null);
    }

    public function test_auto_renewal_recovers_after_earlier_failure(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-AR-4', 'Auto Renew Recovery House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        [$gateway, $subscription] = $this->activateWithFakeGateway($superAdmin, $house, $admin);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->putJson("/api/house/subscriptions/{$subscription->id}/auto-renewal", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertOk();

        FakeRecurringGatewayDriver::$chargeFailure = 'Temporary gateway outage';

        $this->travelTo(Carbon::parse('2027-09-30 10:00:00'));
        $this->artisan('billing:auto-renew')->assertSuccessful();

        $subscription->refresh();
        $this->assertSame('2027-10-03', $subscription->grace_ends_at?->format('Y-m-d'));

        FakeRecurringGatewayDriver::$chargeFailure = null;

        $this->travelTo(Carbon::parse('2027-10-01 10:00:00'));
        $this->artisan('billing:auto-renew')
            ->expectsOutput('Processed 1 automatic renewal(s): 1 succeeded, 0 failed.')
            ->assertSuccessful();

        $subscription->refresh();
        $this->assertSame('active', $subscription->statusEnum()->value);
        $this->assertNull($subscription->grace_ends_at);
        $this->assertSame('2027-10-30', $subscription->end_date?->format('Y-m-d'));

        $schedule = SubscriptionAutoRenewal::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();
        $this->assertTrue($schedule->is_enabled);
        $this->assertSame(0, $schedule->attempt_count);
        $this->assertNull($schedule->last_failure_reason);
        $this->assertSame('2027-10-30', $schedule->next_charge_at?->format('Y-m-d'));
        $this->assertSame(1, SubscriptionRenewal::query()->withoutGlobalScope(HouseScope::class)->count());
    }

    /**
     * Create an active subscription paid through the fake recurring gateway so
     * that a saved token exists.
     *
     * @return array{0: array<string, mixed>, 1: Subscription, 2: GatewayPaymentToken}
     */
    private function activateWithFakeGateway(User $superAdmin, $house, User $admin): array
    {
        $gateway = $this->createGateway($superAdmin, [
            'name' => 'Fake Recurring',
            'driver' => 'fake_recurring',
            'credentials' => ['api_key' => 'fake-secret'],
            'is_active' => true,
        ]);

        $plan = $this->createBillingPlan($superAdmin);
        $orderId = $this->confirmOrder($admin, $house, (int) $plan['id']);

        FakeRecurringGatewayDriver::$recurringToken = 'tok_saved_123';

        $init = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/gateway-checkout", [
                'payment_gateway_id' => $gateway['id'],
            ])
            ->assertCreated()
            ->assertJsonPath('redirect_url', 'https://fake-gateway.test/checkout/'.$this->referenceFromLatestCheckout());

        $reference = (string) $init->json('checkout.reference');

        $callback = $this->postJson("/api/payments/gateway/{$gateway['slug']}/callback", [
            'tran_id' => $reference,
            'bank_tran_id' => 'FAKE-TXN-ACTIVATE',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ])->assertRedirect();

        $this->assertStringContainsString('gateway=success', (string) $callback->headers->get('Location'));

        FakeRecurringGatewayDriver::$recurringToken = null;

        $subscription = $this->withHouseContext($house, fn () => Subscription::query()->firstOrFail());
        $token = GatewayPaymentToken::query()->withoutGlobalScope(HouseScope::class)->firstOrFail();

        return [$gateway, $subscription, $token];
    }

    private function referenceFromLatestCheckout(): string
    {
        return (string) GatewayCheckout::query()
            ->withoutGlobalScope(HouseScope::class)
            ->orderByDesc('id')
            ->value('reference');
    }
}
