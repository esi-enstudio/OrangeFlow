<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Subscription;

trait ResolvesHouseSubscription
{
    protected function findHouseSubscription(int $subscriptionId): Subscription
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->firstOrFail();
    }
}
