<?php

namespace App\Notifications;

use App\Models\PaymentSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class PaymentApprovedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly PaymentSubmission $payment,
        private readonly string $orderNumber,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'payment.approved',
            'payment_id' => $this->payment->getKey(),
            'order_id' => $this->payment->subscription_order_id,
            'order_number' => $this->orderNumber,
            'amount' => $this->payment->amount,
            'currency' => $this->payment->currency,
            'transaction_id' => $this->payment->transaction_id,
            'approved_at' => $this->payment->verified_at?->toIso8601String(),
            'message' => "Payment for order {$this->orderNumber} has been approved.",
        ];
    }
}
