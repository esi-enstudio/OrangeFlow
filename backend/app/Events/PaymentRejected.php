<?php

namespace App\Events;

use App\Models\PaymentSubmission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched after a manual payment is rejected by a Super Admin.
 */
class PaymentRejected
{
    use Dispatchable, SerializesModels;

    public function __construct(public PaymentSubmission $payment) {}
}
