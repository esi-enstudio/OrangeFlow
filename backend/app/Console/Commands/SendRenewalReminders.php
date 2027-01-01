<?php

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\House;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SendRenewalReminders extends Command
{
    protected $signature = 'billing:renewal-reminders';

    protected $description = 'Send duplicate-safe renewal reminders for subscriptions';

    public function handle(NotificationService $notifications): int
    {
        $timezone = (string) config('billing.notification_timezone', config('app.timezone', 'UTC'));
        $today = Carbon::now($timezone)->startOfDay();
        $sent = 0;

        $subscriptions = Subscription::query()
            ->withoutGlobalScope(HouseScope::class)
            ->whereIn('status', [
                SubscriptionStatus::Active->value,
                SubscriptionStatus::Trialing->value,
            ])
            ->whereNotNull('end_date')
            ->get();

        foreach ($subscriptions as $subscription) {
            $endDate = $subscription->end_date?->copy()->setTimezone($timezone)->startOfDay();
            if ($endDate === null) {
                continue;
            }

            $daysRemaining = (int) $today->diffInDays($endDate, false);
            if (! in_array($daysRemaining, [7, 3, 1, 0], true)) {
                continue;
            }

            $house = House::query()->find($subscription->house_id);
            if ($house === null || ! $house->isActive()) {
                continue;
            }

            $offset = $daysRemaining === 0 ? 'expiry-date' : (string) $daysRemaining.'d';
            $baseKey = 'renewal.reminder.'.$offset.':'.$subscription->getKey().':'.$endDate->toDateString();
            $title = $daysRemaining === 0
                ? 'Subscription expires today'
                : "Subscription expires in {$daysRemaining} day".($daysRemaining === 1 ? '' : 's');
            $planName = is_array($subscription->plan_snapshot)
                ? ($subscription->plan_snapshot['name'] ?? 'plan')
                : 'plan';
            $message = "Your subscription '{$planName}' expires on {$endDate->toDateString()}.";

            $members = $house->members()
                ->where('users.is_active', true)
                ->get();

            foreach ($members as $member) {
                if ($notifications->sendOnce(
                    $member,
                    'renewal.reminder',
                    $title,
                    $message,
                    [
                        'entity_type' => 'subscription',
                        'entity_id' => $subscription->getKey(),
                        'subscription_id' => $subscription->getKey(),
                        'end_date' => $endDate->toDateString(),
                        'days_remaining' => $daysRemaining,
                        'action_url' => rtrim((string) config('app.url'), '/').'/billing/renewal',
                    ],
                    $baseKey,
                    $house,
                )) {
                    $sent++;
                }
            }
        }

        $this->info("Sent {$sent} renewal reminder delivery batch(es).");

        return self::SUCCESS;
    }
}
