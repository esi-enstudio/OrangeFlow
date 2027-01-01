<?php

namespace App\Console\Commands;

use App\Services\AutoRenewalService;
use Illuminate\Console\Command;

class ProcessAutoRenewals extends Command
{
    protected $signature = 'billing:auto-renew';

    protected $description = 'Process due automatic subscription renewals through saved gateway tokens';

    public function handle(AutoRenewalService $autoRenewals): int
    {
        $summary = $autoRenewals->processDue();

        $this->info(sprintf(
            'Processed %d automatic renewal(s): %d succeeded, %d failed.',
            $summary['processed'],
            $summary['succeeded'],
            $summary['failed'],
        ));

        return self::SUCCESS;
    }
}
