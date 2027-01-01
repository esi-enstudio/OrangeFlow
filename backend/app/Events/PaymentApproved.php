<?php

namespace App\Events;

use App\Models\PaymentSubmission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched after a manual payment is approved and its order is marked paid.
 *
 * Later phases listen to this event to activate subscriptions and generate
 * invoices; Phase 05 keeps those triggers as extension points.
 */
class PaymentApproved
{
    use Dispatchable, SerializesModels;

    public function __construct(public PaymentSubmission $payment) {}
}
