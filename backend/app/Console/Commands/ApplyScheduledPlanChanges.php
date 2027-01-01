<?php

namespace App\Console\Commands;

use App\Services\PlanChangeService;
use Illuminate\Console\Command;

class ApplyScheduledPlanChanges extends Command
{
    protected $signature = 'billing:apply-scheduled-plan-changes';

    protected $description = 'Apply scheduled subscription plan downgrades on their effective date';

    public function handle(PlanChangeService $planChanges): int
    {
        $applied = $planChanges->applyScheduledChanges();

        $this->info("Applied {$applied} scheduled plan change(s).");

        return self::SUCCESS;
    }
}
