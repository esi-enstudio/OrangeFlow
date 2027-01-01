<?php

namespace App\Console\Commands;

use App\Services\SubscriptionService;
use Illuminate\Console\Command;

class ExpireSubscriptions extends Command
{
    protected $signature = 'subscriptions:expire';

    protected $description = 'Mark active subscriptions as expired after their end date passes';

    public function handle(SubscriptionService $subscriptions): int
    {
        $expired = $subscriptions->expireOverdueSubscriptions();

        $this->info("Expired {$expired} subscription(s).");

        return self::SUCCESS;
    }
}
