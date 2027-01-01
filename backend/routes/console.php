<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:expire')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('subscriptions:expire')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('billing:apply-scheduled-plan-changes')
    ->daily()
    ->withoutOverlapping();

Schedule::command('billing:renewal-reminders')
    ->dailyAt('09:00')
    ->timezone((string) config('billing.notification_timezone', config('app.timezone', 'UTC')))
    ->withoutOverlapping();

Schedule::command('billing:auto-renew')
    ->dailyAt('01:00')
    ->timezone((string) config('billing.notification_timezone', config('app.timezone', 'UTC')))
    ->withoutOverlapping();
