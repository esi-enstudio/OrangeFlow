<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithBilling;
use Tests\TestCase;

class BillingTenantIsolationTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
    }

    public function test_house_b_cannot_access_house_a_billing_records(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $superAdmin = $this->superAdmin();
        $houseA = $this->house('HOUSE-ISO-A', 'House A');
        $houseB = $this->house('HOUSE-ISO-B', 'House B');
        $adminA = $this->member();
        $adminB = $this->member();
        $this->attachHouseAdmin($superAdmin, $houseA, $adminA);
        $this->attachHouseAdmin($superAdmin, $houseB, $adminB);

        $featureId = $this->createFeature($superAdmin, 'Reports', 'reports');
        $plan = $this->createBillingPlan($superAdmin, ['feature_ids' => [$featureId]]);
        $method = $this->createPaymentMethod($superAdmin);

        $orderA = $this->confirmOrder($adminA, $houseA, $plan['id']);
        $paymentA = $this->submitPayment($adminA, $houseA, $orderA, $method['id'], [
            'transaction_id' => 'ISO-A-1',
        ]);
        $this->approvePayment($superAdmin, $paymentA);

        $subscriptionA = $this->withHouseContext(
            $houseA,
            fn (): Subscription => Subscription::query()->firstOrFail(),
        );

        $renewalOrderA = (int) $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionA->getKey()}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');
        $renewalPaymentA = $this->submitPayment($adminA, $houseA, $renewalOrderA, $method['id'], [
            'transaction_id' => 'ISO-A-2',
        ]);
        $this->approvePayment($superAdmin, $renewalPaymentA);

        $invoiceA = (int) $this->withHouseContext(
            $houseA,
            fn (): int => (int) Invoice::query()->orderBy('id')->value('id'),
        );
        $renewalA = (int) $this->withHouseContext(
            $houseA,
            fn (): int => (int) SubscriptionRenewal::query()->value('id'),
        );

        $this->assertGreaterThan(0, $invoiceA);
        $this->assertGreaterThan(0, $renewalA);
        $proofPath = (string) $this->withHouseContext(
            $houseA,
            fn (): string => (string) PaymentSubmission::query()
                ->whereKey($paymentA)
                ->value('proof_path'),
        );
        Storage::disk('local')->assertExists($proofPath);

        // House A can still see its own records.
        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson('/api/house/orders')
            ->assertOk()
            ->assertJsonCount(2, 'orders');
        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson('/api/house/payments')
            ->assertOk()
            ->assertJsonCount(2, 'payments');
        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson('/api/house/invoices')
            ->assertOk()
            ->assertJsonCount(2, 'invoices');
        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson('/api/house/renewals')
            ->assertOk()
            ->assertJsonCount(1, 'renewals');
        $this->actingAs($adminA)
            ->withSession(['active_house_id' => $houseA->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription.id', $subscriptionA->getKey())
            ->assertJsonPath('subscription.status', 'active');

        // House B lists never contain House A records.
        foreach ([
            '/api/house/orders' => 'orders',
            '/api/house/payments' => 'payments',
            '/api/house/invoices' => 'invoices',
            '/api/house/renewals' => 'renewals',
        ] as $url => $key) {
            $this->actingAs($adminB)
                ->withSession(['active_house_id' => $houseB->getKey()])
                ->getJson($url)
                ->assertOk()
                ->assertJsonCount(0, $key);
        }

        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson('/api/house/subscription')
            ->assertOk()
            ->assertJsonPath('subscription', null);

        // House B cannot read, cancel, pay, or download House A records by ID.
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson("/api/house/orders/{$orderA}")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/orders/{$orderA}/cancel")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson("/api/house/payments/{$paymentA}")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->get("/api/house/payments/{$paymentA}/proof")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson("/api/house/invoices/{$invoiceA}")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->get("/api/house/invoices/{$invoiceA}/pdf")
            ->assertNotFound();

        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->post("/api/house/orders/{$orderA}/payments", [
                'payment_method_id' => $method['id'],
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'CROSS-HOUSE-TXN',
                'payment_date' => '2027-09-01',
                'screenshot' => UploadedFile::fake()->image('proof.png', 200, 200),
            ])
            ->assertNotFound();

        // House B cannot touch House A subscription, renewal, or plan change flows.
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson('/api/house/features/reports')
            ->assertForbidden()
            ->assertJsonPath('code', 'subscription_inactive');
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionA->getKey()}/renewal/preview", [
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionA->getKey()}/renewal/confirm", [
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->getJson("/api/house/subscriptions/{$subscriptionA->getKey()}/plan-changes")
            ->assertNotFound();
        $this->actingAs($adminB)
            ->withSession(['active_house_id' => $houseB->getKey()])
            ->postJson("/api/house/subscriptions/{$subscriptionA->getKey()}/plan-change/preview", [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertNotFound();

        // House-scoped model queries return nothing for House A data under House B context.
        $this->withHouseContext($houseB, function (): void {
            $this->assertSame(0, SubscriptionOrder::query()->count());
            $this->assertSame(0, PaymentSubmission::query()->count());
            $this->assertSame(0, Invoice::query()->count());
            $this->assertSame(0, Subscription::query()->count());
            $this->assertSame(0, SubscriptionRenewal::query()->count());
            $this->assertNull(PaymentSubmission::query()->find($this->firstHouseRecordId('payment_submissions')));
        });

        // Super Admins are rejected on House billing routes.
        foreach ([
            '/api/house/orders',
            '/api/house/payments',
            '/api/house/invoices',
            '/api/house/subscription',
            '/api/house/renewals',
        ] as $url) {
            $this->actingAs($superAdmin)
                ->withSession(['active_house_id' => $houseA->getKey()])
                ->getJson($url)
                ->assertForbidden();
        }

        // House A data is unchanged after all cross-House attempts.
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderA,
            'house_id' => (string) $houseA->getKey(),
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('payment_submissions', [
            'id' => $paymentA,
            'house_id' => (string) $houseA->getKey(),
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => $invoiceA,
            'house_id' => (string) $houseA->getKey(),
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscriptionA->getKey(),
            'house_id' => (string) $houseA->getKey(),
            'status' => 'active',
        ]);
        $renewed = $this->withHouseContext(
            $houseA,
            fn (): Subscription => Subscription::query()->findOrFail($subscriptionA->getKey()),
        );
        $this->assertSame('2027-10-30', $renewed->end_date?->format('Y-m-d'));
        $this->assertSame(2, PaymentSubmission::query()->withoutGlobalScopes()->count());
        Storage::disk('local')->assertExists($proofPath);
    }

    private function firstHouseRecordId(string $table): int
    {
        return (int) DB::table($table)->min('id');
    }
}
