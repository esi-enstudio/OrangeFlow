<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvoiceException;
use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\PaymentSubmission;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Services\InvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Tests\TestCase;

class InvoiceBillingHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_record_is_unique_and_immutable(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));

        $house = House::create(['code' => 'HOUSE-INV-1', 'name' => 'Invoice House']);
        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $invoice = Invoice::create([
                'invoice_number' => 'INV-20270110-ABC12345',
                'house_id' => $house->getKey(),
                'status' => InvoiceStatus::Issued,
                'currency' => 'BDT',
                'subtotal' => '1000.00',
                'discount' => '100.00',
                'tax' => '0.00',
                'total' => '900.00',
                'paid_amount' => '900.00',
                'payment_method_snapshot' => ['name' => 'bKash', 'account_number' => '01700000000'],
                'transaction_id' => 'TXN-INV-1',
                'payment_date' => '2027-01-10',
                'house_snapshot' => ['id' => $house->getKey(), 'name' => 'Invoice House'],
                'plan_snapshot' => ['id' => 1, 'name' => 'Professional'],
                'pricing_snapshot' => ['total' => '900.00'],
                'issued_at' => now(),
            ]);

            $this->assertSame(InvoiceStatus::Issued, $invoice->status);
            $this->assertSame('900.00', $invoice->total);
            $this->assertSame('INV-20270110-ABC12345', $invoice->invoice_number);

            $this->expectException(LogicException::class);
            $invoice->total = '800.00';
            $invoice->save();
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }
    }

    public function test_invoice_service_generates_once_for_approved_payment(): void
    {
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));

        $house = House::create(['code' => 'HOUSE-INV-2', 'name' => 'Approved Invoice House']);
        $actor = User::factory()->create(['legacy_role' => 'super_admin']);
        $plan = Plan::factory()->create(['name' => 'Professional', 'slug' => 'professional']);
        $price = PlanPrice::factory()->create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '100.00',
            'duration_days' => 30,
        ]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $order = SubscriptionOrder::create([
                'order_number' => 'SO-INV-TEST-1',
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => SubscriptionOrderStatus::Paid,
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'plan_price' => '1000.00',
                'plan_discount' => '100.00',
                'subtotal' => '900.00',
                'coupon_discount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '900.00',
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => 'Professional', 'slug' => 'professional'],
                'pricing_snapshot' => ['total' => '900.00', 'duration_days' => 30],
            ]);

            $method = PaymentMethod::factory()->create([
                'name' => 'bKash Personal',
                'payment_type' => 'bkash',
            ]);
            $payment = PaymentSubmission::factory()->create([
                'house_id' => $house->getKey(),
                'subscription_order_id' => $order->getKey(),
                'payment_method_id' => $method->getKey(),
                'status' => PaymentStatus::PendingVerification,
                'amount' => '900.00',
                'transaction_id' => 'TXN-INVOICE-GENERATION-1',
                'payment_date' => '2027-02-10',
            ]);
            $payment->status = PaymentStatus::Approved;
            $payment->verified_by = $actor->getKey();
            $payment->verified_at = now();
            $payment->save();

            $service = app(InvoiceService::class);
            $invoice = $service->generateForApprovedPayment($payment->refresh(), $actor);
            $again = $service->generateForApprovedPayment($payment->refresh(), $actor);

            $this->assertSame($invoice->getKey(), $again->getKey());
            $this->assertSame($house->getKey(), $invoice->house_id);
            $this->assertSame($payment->getKey(), $invoice->payment_id);
            $this->assertSame('1000.00', $invoice->subtotal);
            $this->assertSame('100.00', $invoice->discount);
            $this->assertSame('0.00', $invoice->tax);
            $this->assertSame('900.00', $invoice->total);
            $this->assertSame('900.00', $invoice->paid_amount);
            $this->assertSame('TXN-INVOICE-GENERATION-1', $invoice->transaction_id);
            $this->assertStringStartsWith('INV-20270210-', $invoice->invoice_number);
            $this->assertDatabaseCount('invoices', 1);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }
    }

    public function test_renewal_invoice_uses_renewal_billing_period(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        $house = House::create(['code' => 'HOUSE-INV-RENEW', 'name' => 'Renewal Invoice House']);
        $actor = User::factory()->create(['legacy_role' => 'super_admin']);
        $plan = Plan::factory()->create(['name' => 'Professional', 'slug' => 'professional-renew']);
        $price = PlanPrice::factory()->create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
        ]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $initialOrder = SubscriptionOrder::create([
                'order_number' => 'SO-INV-RENEW-1',
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => SubscriptionOrderStatus::Paid,
                'order_type' => SubscriptionOrder::TYPE_NEW,
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'plan_price' => '1000.00',
                'plan_discount' => '0.00',
                'subtotal' => '1000.00',
                'coupon_discount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '1000.00',
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => 'Professional'],
                'pricing_snapshot' => ['total' => '1000.00'],
            ]);

            $subscription = Subscription::create([
                'house_id' => $house->getKey(),
                'subscription_order_id' => $initialOrder->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'start_date' => '2027-01-01',
                'end_date' => '2027-02-28',
                'activated_at' => now(),
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => 'Professional'],
                'price_snapshot' => ['total' => '1000.00'],
            ]);

            $renewalOrder = SubscriptionOrder::create([
                'order_number' => 'SO-INV-RENEW-2',
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => SubscriptionOrderStatus::Paid,
                'order_type' => SubscriptionOrder::TYPE_RENEWAL,
                'renewal_subscription_id' => $subscription->getKey(),
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'plan_price' => '1000.00',
                'plan_discount' => '0.00',
                'subtotal' => '1000.00',
                'coupon_discount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '1000.00',
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => 'Professional'],
                'pricing_snapshot' => ['total' => '1000.00'],
            ]);

            SubscriptionRenewal::create([
                'house_id' => $house->getKey(),
                'subscription_id' => $subscription->getKey(),
                'subscription_order_id' => $renewalOrder->getKey(),
                'renewal_type' => 'extension',
                'previous_status' => 'active',
                'previous_start_date' => '2027-01-01',
                'previous_end_date' => '2027-02-28',
                'new_start_date' => '2027-03-01',
                'new_end_date' => '2027-03-30',
                'duration_days' => 30,
                'billing_cycle' => 'monthly',
                'amount' => '1000.00',
                'currency' => 'BDT',
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => 'Professional'],
                'price_snapshot' => ['total' => '1000.00'],
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ]);

            $payment = PaymentSubmission::factory()->create([
                'house_id' => $house->getKey(),
                'subscription_order_id' => $renewalOrder->getKey(),
                'payment_method_id' => PaymentMethod::factory()->create()->getKey(),
                'status' => PaymentStatus::PendingVerification,
                'amount' => '1000.00',
                'transaction_id' => 'TXN-INVOICE-RENEW-1',
                'payment_date' => '2027-03-01',
            ]);
            $payment->status = PaymentStatus::Approved;
            $payment->verified_by = $actor->getKey();
            $payment->verified_at = now();
            $payment->save();

            $invoice = app(InvoiceService::class)->generateForApprovedPayment($payment->refresh(), $actor);

            $this->assertSame('2027-03-01', $invoice->billing_period_start?->format('Y-m-d'));
            $this->assertSame('2027-03-30', $invoice->billing_period_end?->format('Y-m-d'));
            $this->assertSame('1000.00', $invoice->subtotal);
            $this->assertSame('0.00', $invoice->discount);
            $this->assertSame('1000.00', $invoice->total);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }
    }

    public function test_pending_payment_never_generates_invoice(): void
    {
        $house = House::create(['code' => 'HOUSE-INV-3', 'name' => 'Pending Invoice House']);
        $actor = User::factory()->create(['legacy_role' => 'super_admin']);
        $plan = Plan::factory()->create();
        $price = PlanPrice::factory()->create(['plan_id' => $plan->getKey()]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $order = SubscriptionOrder::create([
                'order_number' => 'SO-INV-TEST-2',
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => SubscriptionOrderStatus::PendingPayment,
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'plan_price' => '1000.00',
                'plan_discount' => '0.00',
                'subtotal' => '1000.00',
                'coupon_discount' => '0.00',
                'tax_amount' => '0.00',
                'total_amount' => '1000.00',
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => $plan->name],
                'pricing_snapshot' => ['total' => '1000.00'],
            ]);
            $method = PaymentMethod::factory()->create();
            $payment = PaymentSubmission::factory()->create([
                'house_id' => $house->getKey(),
                'subscription_order_id' => $order->getKey(),
                'payment_method_id' => $method->getKey(),
                'status' => PaymentStatus::PendingVerification,
                'amount' => '1000.00',
            ]);

            $this->expectException(InvoiceException::class);
            app(InvoiceService::class)->generateForApprovedPayment($payment, $actor);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }
    }

    public function test_invoice_http_routes_require_authentication(): void
    {
        $this->getJson('/api/house/invoices')->assertUnauthorized();
        $this->getJson('/api/house/invoices/1')->assertUnauthorized();
        $this->getJson('/api/house/invoices/1/pdf')->assertUnauthorized();
        $this->getJson('/api/admin/invoices')->assertUnauthorized();
    }

    public function test_billing_history_route_requires_authentication(): void
    {
        $this->getJson('/api/house/billing-history')->assertUnauthorized();
    }

    public function test_invoice_pdf_template_renders_a_pdf_payload(): void
    {
        $house = House::create(['code' => 'HOUSE-INV-PDF', 'name' => 'PDF Invoice House']);
        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $invoice = Invoice::create([
                'invoice_number' => 'INV-20270210-PDF12345',
                'house_id' => $house->getKey(),
                'status' => InvoiceStatus::Issued,
                'currency' => 'BDT',
                'subtotal' => '1000.00',
                'discount' => '100.00',
                'tax' => '0.00',
                'total' => '900.00',
                'paid_amount' => '900.00',
                'billing_period_start' => '2027-02-10',
                'billing_period_end' => '2027-03-11',
                'payment_date' => '2027-02-10',
                'transaction_id' => 'TXN-PDF-1',
                'house_snapshot' => ['id' => $house->getKey(), 'name' => 'PDF Invoice House'],
                'plan_snapshot' => ['name' => 'Professional'],
                'pricing_snapshot' => ['total' => '900.00'],
                'payment_method_snapshot' => ['name' => 'bKash Personal'],
                'issued_at' => now(),
            ]);

            $pdf = Pdf::loadView('invoices.pdf', ['invoice' => $invoice])->output();

            $this->assertStringStartsWith('%PDF-', $pdf);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }
    }
}
