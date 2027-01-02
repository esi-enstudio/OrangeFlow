<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvoiceException;
use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Support\DateValue;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly NotificationService $notifications,
    ) {}

    public function generateForApprovedPayment(
        PaymentSubmission $payment,
        ?User $actor = null,
    ): Invoice {
        return DB::transaction(function () use ($payment, $actor): Invoice {
            $lockedPayment = PaymentSubmission::query()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $status = $lockedPayment->status instanceof PaymentStatus
                ? $lockedPayment->status
                : PaymentStatus::from((string) $lockedPayment->status);

            if ($status !== PaymentStatus::Approved) {
                throw InvoiceException::paymentNotApproved();
            }

            $existing = Invoice::query()
                ->where('payment_id', $lockedPayment->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $order = SubscriptionOrder::query()
                ->whereKey($lockedPayment->subscription_order_id)
                ->lockForUpdate()
                ->firstOrFail();
            $orderStatus = $order->status instanceof SubscriptionOrderStatus
                ? $order->status
                : SubscriptionOrderStatus::from((string) $order->status);

            if ($orderStatus !== SubscriptionOrderStatus::Paid) {
                throw InvoiceException::orderNotPaid();
            }

            $house = House::query()
                ->whereKey($lockedPayment->house_id)
                ->lockForUpdate()
                ->firstOrFail();

            $subscription = Subscription::query()
                ->where('house_id', $house->getKey())
                ->where('subscription_order_id', $order->getKey())
                ->first();

            if ($subscription === null && $order->isPlanChange() && $order->plan_change_id !== null) {
                $planChange = SubscriptionPlanChange::query()
                    ->whereKey($order->plan_change_id)
                    ->first();

                if ($planChange !== null) {
                    $subscription = Subscription::query()
                        ->where('house_id', $house->getKey())
                        ->whereKey($planChange->subscription_id)
                        ->first();
                }
            }

            $billingStart = null;
            $billingEnd = null;

            if ($order->isRenewal()) {
                $renewal = SubscriptionRenewal::query()
                    ->where('subscription_order_id', $order->getKey())
                    ->first();

                if ($renewal !== null) {
                    $billingStart = DateValue::toDateString($renewal->new_start_date);
                    $billingEnd = DateValue::toDateString($renewal->new_end_date);
                }
            } elseif ($order->isPlanChange()) {
                // Upgrades apply immediately, so the billed period starts on the approval day.
                $billingEnd = $subscription?->end_date?->copy()->toDateString();
                $billingStart = $billingEnd === null ? null : now()->startOfDay()->toDateString();
            }

            if ($billingStart === null) {
                $billingStart = $subscription?->start_date?->copy()->toDateString();
                $billingEnd = $subscription?->end_date?->copy()->toDateString();
            }

            if ($billingStart === null) {
                $start = $order->created_at?->copy()->startOfDay() ?? now()->startOfDay();
                $billingStart = $start->toDateString();
                $billingEnd = $start->copy()
                    ->addDays(max(1, (int) $order->duration_days) - 1)
                    ->toDateString();
            }

            $planSnapshot = is_array($order->plan_snapshot)
                ? $order->plan_snapshot
                : [];
            $pricingSnapshot = is_array($order->pricing_snapshot)
                ? $order->pricing_snapshot
                : [];
            $methodSnapshot = is_array($lockedPayment->payment_method_snapshot)
                ? $lockedPayment->payment_method_snapshot
                : [];

            // The invoice subtotal is the gross plan price. The discount is the
            // effective reduction (plan discount, coupon, and plan-change credit)
            // so that subtotal + tax - discount always equals the order total.
            $subtotal = Money::normalize((string) $order->plan_price);
            $tax = Money::normalize((string) $order->tax_amount);
            $total = Money::normalize((string) $order->total_amount);
            $discount = Money::subtract(Money::add($subtotal, $tax), $total);

            if (Money::compare($discount, '0.00') < 0) {
                $discount = '0.00';
            }

            $paidAmount = Money::normalize((string) $lockedPayment->amount);

            $distributorName = trim((string) config('app.name'));
            if ($distributorName === '' || $distributorName === 'Laravel') {
                $distributorName = 'OrangeFlow';
            }

            $invoice = Invoice::create([
                'invoice_number' => $this->generateInvoiceNumber(),
                'house_id' => $house->getKey(),
                'subscription_id' => $subscription?->getKey(),
                'subscription_order_id' => $order->getKey(),
                'payment_id' => $lockedPayment->getKey(),
                'plan_id' => $order->plan_id,
                'plan_price_id' => $order->plan_price_id,
                'approved_by' => $actor?->getKey(),
                'status' => InvoiceStatus::Issued,
                'currency' => $order->currency,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'paid_amount' => $paidAmount,
                'billing_period_start' => $billingStart,
                'billing_period_end' => $billingEnd,
                'payment_date' => $lockedPayment->payment_date?->format('Y-m-d')
                    ?? now()->toDateString(),
                'transaction_id' => $lockedPayment->transaction_id,
                'distributor_name' => $distributorName,
                'house_snapshot' => [
                    'id' => $house->getKey(),
                    'name' => $house->name,
                    'code' => $house->code,
                    'email' => $house->email,
                    'address' => $house->address,
                ],
                'plan_snapshot' => $planSnapshot,
                'pricing_snapshot' => $pricingSnapshot,
                'payment_method_snapshot' => $methodSnapshot,
                'issued_at' => now(),
            ]);

            $this->auditLog->record(
                'invoice.generated',
                $invoice,
                [],
                [
                    'invoice_number' => $invoice->invoice_number,
                    'status' => InvoiceStatus::Issued->value,
                    'house_id' => (string) $invoice->house_id,
                    'subscription_order_id' => $invoice->subscription_order_id,
                    'payment_id' => $invoice->payment_id,
                    'total' => $invoice->total,
                    'currency' => $invoice->currency,
                    'payment_date' => $invoice->payment_date?->format('Y-m-d'),
                    'transaction_id' => $invoice->transaction_id,
                ],
                $actor,
            );

            $this->notifications->notifyHouseMembers(
                $house,
                'invoice.generated',
                'Invoice generated',
                "Invoice {$invoice->invoice_number} was generated for payment {$lockedPayment->transaction_id}.",
                [
                    'entity_type' => 'invoice',
                    'entity_id' => $invoice->getKey(),
                    'invoice_id' => $invoice->getKey(),
                    'invoice_number' => $invoice->invoice_number,
                    'payment_id' => $lockedPayment->getKey(),
                    'action_url' => rtrim((string) config('app.url'), '/').'/billing/history',
                ],
                'invoice.generated:'.$invoice->getKey(),
            );

            return $invoice->refresh();
        });
    }

    private function generateInvoiceNumber(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $number = 'INV-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));

            if (! Invoice::query()->where('invoice_number', $number)->exists()) {
                return $number;
            }
        }

        throw new \RuntimeException('Unable to generate a unique invoice number.');
    }
}
