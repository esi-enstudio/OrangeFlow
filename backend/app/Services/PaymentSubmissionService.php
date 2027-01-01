<?php

namespace App\Services;

use App\Enums\PaymentMethodType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\PaymentProofProcessingException;
use App\Models\House;
use App\Models\PaymentMethod;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentSubmissionService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly SubscriptionOrderService $orders,
        private readonly PaymentProofService $proofs,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function submit(
        SubscriptionOrder $order,
        array $data,
        ?UploadedFile $screenshot,
        User $actor,
    ): PaymentSubmission {
        $method = PaymentMethod::query()->find((int) $data['payment_method_id']);

        if ($method === null || ! $method->is_active) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['The selected payment method is not available.'],
            ]);
        }

        $senderNumber = $this->normalizeNullableString($data['sender_number'] ?? null);

        if ($method->requiresSenderNumber() && $senderNumber === null) {
            throw ValidationException::withMessages([
                'sender_number' => ['Sender number is required for this payment method.'],
            ]);
        }

        if ((bool) config('billing.payment_screenshot_required', true) && $screenshot === null) {
            throw ValidationException::withMessages([
                'screenshot' => ['The payment screenshot is required.'],
            ]);
        }

        $amount = Money::normalize((string) $data['amount']);
        $orderTotal = Money::normalize((string) $order->total_amount);

        if (Money::compare($amount, $orderTotal) !== 0) {
            throw ValidationException::withMessages([
                'amount' => ['The payment amount must match the order total.'],
            ]);
        }

        $transactionId = $this->normalizeTransactionId((string) $data['transaction_id']);

        if ($this->transactionIdExists($transactionId)) {
            throw ValidationException::withMessages([
                'transaction_id' => ['This transaction ID has already been submitted.'],
            ]);
        }

        $proofContents = null;
        $proofPath = null;

        if ($screenshot !== null) {
            try {
                $proofContents = $this->proofs->process($screenshot);
            } catch (PaymentProofProcessingException) {
                throw ValidationException::withMessages([
                    'screenshot' => ['The uploaded payment proof could not be processed. Please try another image.'],
                ]);
            }

            $proofPath = $this->proofs->generatePath((string) $order->house_id);
        }

        $proofStored = false;

        try {
            $payment = DB::transaction(function () use (
                $order,
                $data,
                $actor,
                $amount,
                $senderNumber,
                $transactionId,
                $proofContents,
                $proofPath,
                &$proofStored,
            ): ?PaymentSubmission {
                $lockedOrder = SubscriptionOrder::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $lockedOrder->status === SubscriptionOrderStatus::PendingPayment
                    && $lockedOrder->isOverdue()
                ) {
                    $this->orders->transition(
                        $lockedOrder,
                        SubscriptionOrderStatus::Expired,
                        null,
                    );

                    return null;
                }

                $lockedMethod = PaymentMethod::query()
                    ->whereKey((int) $data['payment_method_id'])
                    ->lockForUpdate()
                    ->first();

                if ($lockedMethod === null || ! $lockedMethod->is_active) {
                    throw ValidationException::withMessages([
                        'payment_method_id' => ['The selected payment method is not available.'],
                    ]);
                }

                if ($lockedMethod->requiresSenderNumber() && $senderNumber === null) {
                    throw ValidationException::withMessages([
                        'sender_number' => ['Sender number is required for this payment method.'],
                    ]);
                }

                if (Money::compare($amount, (string) $lockedOrder->total_amount) !== 0) {
                    throw ValidationException::withMessages([
                        'amount' => ['The payment amount must match the order total.'],
                    ]);
                }

                if ($this->transactionIdExists($transactionId)) {
                    throw ValidationException::withMessages([
                        'transaction_id' => ['This transaction ID has already been submitted.'],
                    ]);
                }

                $updatedOrder = $this->orders->markPaymentSubmitted($lockedOrder, $actor);

                $payment = PaymentSubmission::create([
                    'house_id' => (string) $updatedOrder->house_id,
                    'subscription_order_id' => $updatedOrder->getKey(),
                    'payment_method_id' => $lockedMethod->getKey(),
                    'user_id' => $actor->getKey(),
                    'status' => PaymentStatus::PendingVerification,
                    'currency' => $updatedOrder->currency,
                    'amount' => $amount,
                    'sender_number' => $senderNumber,
                    'transaction_id' => $transactionId,
                    'payment_date' => $data['payment_date'],
                    'note' => $this->normalizeNullableString($data['note'] ?? null),
                    'proof_path' => $proofPath,
                    'proof_size' => $proofContents !== null ? strlen($proofContents) : null,
                    'proof_mime' => $proofContents !== null ? 'image/webp' : null,
                    'payment_method_snapshot' => $this->methodSnapshot($lockedMethod),
                ]);

                if ($proofContents !== null && $proofPath !== null) {
                    $this->proofs->store($proofPath, $proofContents);
                    $proofStored = true;
                }

                $this->auditLog->record(
                    'payment.submitted',
                    $payment,
                    [],
                    [
                        'house_id' => (string) $payment->house_id,
                        'subscription_order_id' => $payment->subscription_order_id,
                        'order_number' => $updatedOrder->order_number,
                        'payment_method_id' => $payment->payment_method_id,
                        'payment_method_name' => $payment->payment_method_snapshot['name'] ?? null,
                        'amount' => $payment->amount,
                        'currency' => $payment->currency,
                        'transaction_id' => $payment->transaction_id,
                        'payment_date' => $this->dateString($payment->payment_date),
                        'status' => $payment->status->value,
                        'has_proof' => $payment->proof_path !== null,
                    ],
                    $actor,
                );

                $house = House::query()->find($payment->house_id);
                if ($house !== null) {
                    $this->notifications->notifyHouseMembers(
                        $house,
                        'payment.submitted',
                        'Payment submitted',
                        "Payment for order {$lockedOrder->order_number} was submitted and is awaiting verification.",
                        [
                            'entity_type' => 'payment',
                            'entity_id' => $payment->getKey(),
                            'payment_id' => $payment->getKey(),
                            'order_id' => $lockedOrder->getKey(),
                            'order_number' => $lockedOrder->order_number,
                            'action_url' => rtrim((string) config('app.url'), '/').'/billing/payments',
                        ],
                        'payment.submitted:'.$payment->getKey(),
                    );
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            if ($proofStored && $proofPath !== null) {
                $this->proofs->delete($proofPath);
            }

            throw ValidationException::withMessages([
                'transaction_id' => ['This transaction ID has already been submitted.'],
            ]);
        } catch (Throwable $exception) {
            if ($proofStored && $proofPath !== null) {
                $this->proofs->delete($proofPath);
            }

            throw $exception;
        }

        if ($payment === null) {
            throw InvalidOrderStatusTransitionException::expiredPayment();
        }

        return $payment;
    }

    private function transactionIdExists(string $transactionId): bool
    {
        return PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->where('transaction_id', $transactionId)
            ->exists();
    }

    private function normalizeTransactionId(string $transactionId): string
    {
        return strtoupper(trim($transactionId));
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function methodSnapshot(PaymentMethod $method): array
    {
        $type = $method->payment_type instanceof PaymentMethodType
            ? $method->payment_type
            : PaymentMethodType::from((string) $method->payment_type);

        return [
            'id' => $method->getKey(),
            'name' => $method->name,
            'payment_type' => $type->value,
            'payment_type_label' => $type->label(),
            'account_number' => $method->account_number,
            'account_type' => $method->account_type,
            'instructions' => $method->instructions,
            'logo_url' => $method->logoUrl(),
            'requires_sender_number' => $type->requiresSenderNumber(),
        ];
    }

    private function dateString(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return (string) $date;
    }
}
