<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\PaymentMethodType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionOrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentSubmission;

trait FormatsPaymentPayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function paymentMethodPayload(PaymentMethod $method): array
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
            'is_active' => $method->is_active,
            'requires_sender_number' => $type->requiresSenderNumber(),
            'created_at' => $method->created_at?->toIso8601String(),
            'updated_at' => $method->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function paymentPayload(PaymentSubmission $payment, bool $admin = false): array
    {
        $status = $payment->status instanceof PaymentStatus
            ? $payment->status
            : PaymentStatus::from((string) $payment->status);
        $snapshot = $payment->payment_method_snapshot ?? [];
        $snapshotType = isset($snapshot['payment_type']) && is_string($snapshot['payment_type'])
            ? $snapshot['payment_type']
            : null;
        $type = $snapshotType !== null ? PaymentMethodType::tryFrom($snapshotType) : null;
        $order = $payment->relationLoaded('order') ? $payment->order : null;
        $user = $payment->relationLoaded('user') ? $payment->user : null;
        $verifier = $payment->relationLoaded('verifiedBy') ? $payment->verifiedBy : null;
        $paymentDate = $payment->payment_date;

        return [
            'id' => $payment->getKey(),
            'order_id' => $payment->subscription_order_id,
            'order' => $order === null ? null : [
                'id' => $order->getKey(),
                'order_number' => $order->order_number,
                'status' => $order->status instanceof SubscriptionOrderStatus
                    ? $order->status->value
                    : (string) $order->status,
                'status_label' => $order->status instanceof SubscriptionOrderStatus
                    ? $order->status->label()
                    : null,
                'total' => $order->total_amount,
                'currency' => $order->currency,
            ],
            'payment_method' => [
                'id' => $payment->payment_method_id,
                'name' => $snapshot['name'] ?? null,
                'payment_type' => $type?->value ?? $snapshotType,
                'payment_type_label' => $snapshot['payment_type_label'] ?? $type?->label(),
                'account_number' => $snapshot['account_number'] ?? null,
                'account_type' => $snapshot['account_type'] ?? null,
                'instructions' => $snapshot['instructions'] ?? null,
                'logo_url' => $snapshot['logo_url'] ?? null,
                'requires_sender_number' => (bool) ($snapshot['requires_sender_number'] ?? $type?->requiresSenderNumber()),
            ],
            'channel' => $payment->channel ?? 'manual',
            'payment_gateway_id' => $payment->payment_gateway_id,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'sender_number' => $payment->sender_number,
            'transaction_id' => $payment->transaction_id,
            'payment_date' => $paymentDate instanceof \DateTimeInterface
                ? $paymentDate->format('Y-m-d')
                : (is_string($paymentDate) ? $paymentDate : null),
            'note' => $payment->note,
            'status' => $status->value,
            'status_label' => $status->label(),
            'proof_available' => $payment->hasProof(),
            'proof_url' => $payment->hasProof()
                ? ($admin ? '/api/admin/payments/' : '/api/house/payments/').$payment->getKey().'/proof'
                : null,
            'submitted_by' => $user === null ? null : [
                'id' => $user->getKey(),
                'name' => $user->name,
            ],
            'verified_by' => $verifier === null ? null : [
                'id' => $verifier->getKey(),
                'name' => $verifier->name,
            ],
            'verified_at' => $payment->verified_at?->toIso8601String(),
            'rejection_reason' => $payment->rejection_reason,
            'created_at' => $payment->created_at?->toIso8601String(),
            'updated_at' => $payment->updated_at?->toIso8601String(),
        ];
    }
}
