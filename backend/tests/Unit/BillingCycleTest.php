<?php

namespace Tests\Unit;

use App\Enums\BillingCycle;
use PHPUnit\Framework\TestCase;

class BillingCycleTest extends TestCase
{
    public function test_each_billing_cycle_has_its_default_duration_and_label(): void
    {
        $this->assertSame(30, BillingCycle::Monthly->defaultDurationDays());
        $this->assertSame(90, BillingCycle::Quarterly->defaultDurationDays());
        $this->assertSame(365, BillingCycle::Yearly->defaultDurationDays());

        $this->assertSame('Monthly', BillingCycle::Monthly->label());
        $this->assertSame('Quarterly', BillingCycle::Quarterly->label());
        $this->assertSame('Yearly', BillingCycle::Yearly->label());

        $this->assertSame(0, BillingCycle::Monthly->sortOrder());
        $this->assertSame(1, BillingCycle::Quarterly->sortOrder());
        $this->assertSame(2, BillingCycle::Yearly->sortOrder());
    }

    public function test_unknown_billing_cycles_are_rejected(): void
    {
        $this->assertNull(BillingCycle::tryFrom('weekly'));
        $this->assertNull(BillingCycle::tryFrom(''));
        $this->assertSame(BillingCycle::Yearly, BillingCycle::from('yearly'));
    }
}
