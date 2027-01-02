<?php

namespace App\Services;

use App\Models\House;
use App\Models\Invoice;
use App\Models\PaymentSubmission;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionRenewal;

class BillingHistoryService
{
    /**
     * @return array<string, mixed>
     */
    public function history(House $house): array
    {
        return [
            'orders' => SubscriptionOrder::query()
                ->where('house_id', $house->getKey())
                ->with(['plan', 'planPrice', 'coupon'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
            'payments' => PaymentSubmission::query()
                ->where('house_id', $house->getKey())
                ->with(['order', 'paymentMethod', 'user'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
            'invoices' => Invoice::query()
                ->where('house_id', $house->getKey())
                ->orderByDesc('issued_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
            'renewals' => SubscriptionRenewal::query()
                ->where('house_id', $house->getKey())
                ->with(['order', 'payment', 'approvedBy'])
                ->orderByDesc('approved_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
            'plan_changes' => SubscriptionPlanChange::query()
                ->where('house_id', $house->getKey())
                ->with('order')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
        ];
    }
}
