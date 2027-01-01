<?php

namespace App\Console\Commands;

use App\Services\SubscriptionOrderService;
use Illuminate\Console\Command;

class ExpireSubscriptionOrders extends Command
{
    protected $signature = 'orders:expire';

    protected $description = 'Mark unpaid subscription orders as expired after their expiry time';

    public function handle(SubscriptionOrderService $orders): int
    {
        $expired = $orders->expireOverdueOrders();

        $this->info("Expired {$expired} subscription order(s).");

        return self::SUCCESS;
    }
}
