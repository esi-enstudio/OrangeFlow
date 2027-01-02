<?php

namespace Tests\Unit;

use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SubscriptionCalculationTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_active_renewal_extends_from_the_day_after_the_current_end_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-09-15 10:00:00'));

        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);

        $period = $subscription->renewalPeriod(30);

        $this->assertSame('extension', $period['mode']);
        $this->assertSame('2027-10-01', $period['start']->toDateString());
        $this->assertSame('2027-10-30', $period['end']->toDateString());
    }

    public function test_renewal_on_the_end_date_still_extends_instead_of_restarting(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-09-30 23:59:00'));

        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);

        $period = $subscription->renewalPeriod(30);

        $this->assertSame('extension', $period['mode']);
        $this->assertSame('2027-10-01', $period['start']->toDateString());
        $this->assertSame('2027-10-30', $period['end']->toDateString());
    }

    public function test_overdue_or_expired_subscriptions_restart_from_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-10-02 08:00:00'));

        $overdueActive = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);
        $expired = new Subscription([
            'status' => 'expired',
            'end_date' => '2027-12-31',
        ]);

        foreach ([$overdueActive, $expired] as $subscription) {
            $period = $subscription->renewalPeriod(90);

            $this->assertSame('restart', $period['mode']);
            $this->assertSame('2027-10-02', $period['start']->toDateString());
            $this->assertSame('2027-12-30', $period['end']->toDateString());
        }
    }

    public function test_renewal_duration_is_at_least_one_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-09-15 10:00:00'));

        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);

        $period = $subscription->renewalPeriod(0);

        $this->assertSame('2027-10-01', $period['start']->toDateString());
        $this->assertSame('2027-10-01', $period['end']->toDateString());
    }

    public function test_access_is_inclusive_through_end_date_and_expires_the_next_day(): void
    {
        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);

        Carbon::setTestNow(Carbon::parse('2027-09-30 23:59:00'));
        $this->assertTrue($subscription->hasAccess());

        Carbon::setTestNow(Carbon::parse('2027-10-01 00:01:00'));
        $this->assertFalse($subscription->hasAccess());
    }

    public function test_grace_period_keeps_access_until_its_inclusive_end_date(): void
    {
        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);
        $subscription->grace_ends_at = '2027-10-03';

        Carbon::setTestNow(Carbon::parse('2027-10-03 12:00:00'));
        $this->assertTrue($subscription->hasAccess());

        Carbon::setTestNow(Carbon::parse('2027-10-04 00:01:00'));
        $this->assertFalse($subscription->hasAccess());
    }

    public function test_remaining_days_are_inclusive_and_use_grace_end_when_later(): void
    {
        $subscription = new Subscription([
            'status' => 'active',
            'end_date' => '2027-09-30',
        ]);
        $subscription->grace_ends_at = '2027-10-03';

        Carbon::setTestNow(Carbon::parse('2027-09-30 10:00:00'));
        $this->assertSame(4, $subscription->remainingDays());

        Carbon::setTestNow(Carbon::parse('2027-10-04 10:00:00'));
        $this->assertSame(0, $subscription->remainingDays());
    }
}
