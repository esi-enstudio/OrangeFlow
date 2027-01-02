<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\NotificationDelivery;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\AutomatedBillingNotification;
use App\Services\NotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NotificationAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_delivery_dedupe_is_unique_and_retryable(): void
    {
        $delivery = NotificationDelivery::create([
            'dedupe_key' => 'renewal.reminder.7d:1:2027-09-30',
            'notification_type' => 'renewal.reminder',
            'entity_type' => 'subscription',
            'entity_id' => 1,
            'channel' => 'database',
            'status' => 'queued',
            'attempts' => 1,
        ]);

        $this->assertSame('queued', $delivery->status);

        $delivery->markSent();
        $this->assertSame('sent', $delivery->fresh()->status);

        $delivery = NotificationDelivery::query()->firstOrFail();
        $delivery->markFailed('mail transport unavailable');
        $this->assertSame('failed', $delivery->fresh()->status);
        $delivery->markQueued();
        $this->assertSame('queued', $delivery->fresh()->status);

        try {
            NotificationDelivery::create([
                'dedupe_key' => 'renewal.reminder.7d:1:2027-09-30',
                'notification_type' => 'renewal.reminder',
                'entity_type' => 'subscription',
                'entity_id' => 1,
                'channel' => 'database',
                'status' => 'queued',
                'attempts' => 1,
            ]);
            $this->fail('Duplicate notification dedupe keys must be rejected.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_send_once_deduplicates_and_retries_failed_delivery(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $service = app(NotificationService::class);

        $first = $service->sendOnce(
            $user,
            'renewal.reminder',
            'Renewal reminder',
            'Your subscription expires soon.',
            ['subscription_id' => 1],
            'renewal.reminder.7d:1:2027-09-30',
        );
        $second = $service->sendOnce(
            $user,
            'renewal.reminder',
            'Renewal reminder',
            'Your subscription expires soon.',
            ['subscription_id' => 1],
            'renewal.reminder.7d:1:2027-09-30',
        );

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertDatabaseCount('notification_deliveries', 2);

        NotificationDelivery::query()
            ->where('dedupe_key', 'renewal.reminder.7d:1:2027-09-30:database')
            ->firstOrFail()
            ->markFailed('mail transport unavailable');

        $retried = $service->sendOnce(
            $user,
            'renewal.reminder',
            'Renewal reminder',
            'Your subscription expires soon.',
            ['subscription_id' => 1],
            'renewal.reminder.7d:1:2027-09-30',
        );

        $this->assertTrue($retried);
        $this->assertSame(
            'queued',
            NotificationDelivery::query()
                ->where('dedupe_key', 'renewal.reminder.7d:1:2027-09-30:database')
                ->firstOrFail()
                ->status,
        );
    }

    public function test_seven_day_reminder_is_sent_once(): void
    {
        Notification::fake();
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $house = House::create(['code' => 'HOUSE-NOTIFY-1', 'name' => 'Notify House']);
        $member = User::factory()->create(['legacy_role' => 'member', 'is_active' => true]);
        setPermissionsTeamId($house->getKey());
        $role = Role::query()->create([
            'name' => 'Member',
            'guard_name' => 'web',
            'house_id' => $house->getKey(),
        ]);
        $member->assignRole($role);
        setPermissionsTeamId(null);
        $plan = Plan::factory()->create();
        $price = PlanPrice::factory()->create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            Subscription::create([
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'start_date' => '2027-08-01',
                'end_date' => '2027-09-08',
                'activated_at' => now(),
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => $plan->name],
                'price_snapshot' => ['total' => '1000.00'],
            ]);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }

        Artisan::call('billing:renewal-reminders');
        Artisan::call('billing:renewal-reminders');

        $this->assertSame(
            2,
            NotificationDelivery::query()
                ->where('notification_type', 'renewal.reminder')
                ->count(),
        );
    }

    public function test_renewal_reminder_notifies_every_active_member_once(): void
    {
        Notification::fake();
        $this->travelTo(Carbon::parse('2027-09-01 10:00:00'));

        $house = House::create(['code' => 'HOUSE-NOTIFY-4', 'name' => 'Multi Member Reminder House']);
        $role = Role::query()->create([
            'name' => 'Reminder Member',
            'guard_name' => 'web',
            'house_id' => $house->getKey(),
        ]);
        $members = User::factory()->count(2)->create([
            'legacy_role' => 'member',
            'is_active' => true,
        ]);
        $inactiveMember = User::factory()->create([
            'legacy_role' => 'member',
            'is_active' => false,
        ]);
        setPermissionsTeamId($house->getKey());
        $members->each(fn (User $member) => $member->assignRole($role));
        $inactiveMember->assignRole($role);
        setPermissionsTeamId(null);

        $plan = Plan::factory()->create();
        $price = PlanPrice::factory()->create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            Subscription::create([
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'start_date' => '2027-08-01',
                'end_date' => '2027-09-08',
                'activated_at' => now(),
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => $plan->name],
                'price_snapshot' => ['total' => '1000.00'],
            ]);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }

        Artisan::call('billing:renewal-reminders');
        Artisan::call('billing:renewal-reminders');

        foreach ($members as $member) {
            $this->assertSame(
                2,
                NotificationDelivery::query()
                    ->where('notification_type', 'renewal.reminder')
                    ->where('user_id', $member->getKey())
                    ->count(),
            );
            Notification::assertSentTo($member, AutomatedBillingNotification::class);
        }

        $this->assertSame(
            0,
            NotificationDelivery::query()
                ->where('notification_type', 'renewal.reminder')
                ->where('user_id', $inactiveMember->getKey())
                ->count(),
        );
        $this->assertSame(
            4,
            NotificationDelivery::query()
                ->where('notification_type', 'renewal.reminder')
                ->count(),
        );
    }

    public function test_renewal_reminder_uses_configured_timezone_for_end_date(): void
    {
        Notification::fake();
        config(['billing.notification_timezone' => 'America/New_York']);
        $this->travelTo(Carbon::parse('2027-09-01 12:00:00', 'UTC'));

        $house = House::create(['code' => 'HOUSE-NOTIFY-5', 'name' => 'Timezone Reminder House']);
        $member = User::factory()->create(['legacy_role' => 'member', 'is_active' => true]);
        setPermissionsTeamId($house->getKey());
        $role = Role::query()->create([
            'name' => 'Timezone Member',
            'guard_name' => 'web',
            'house_id' => $house->getKey(),
        ]);
        $member->assignRole($role);
        setPermissionsTeamId(null);

        $plan = Plan::factory()->create();
        $price = PlanPrice::factory()->create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'duration_days' => 30,
        ]);

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            $subscription = Subscription::create([
                'house_id' => $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'start_date' => '2027-08-01',
                'end_date' => '2027-09-08',
                'activated_at' => now(),
                'plan_snapshot' => ['id' => $plan->getKey(), 'name' => $plan->name],
                'price_snapshot' => ['total' => '1000.00'],
            ]);
        } finally {
            setPermissionsTeamId(null);
            tenancy()->end();
        }

        Artisan::call('billing:renewal-reminders');

        $this->assertSame(
            2,
            NotificationDelivery::query()
                ->where('notification_type', 'renewal.reminder')
                ->where('user_id', $member->getKey())
                ->count(),
        );
        $this->assertDatabaseHas('notification_deliveries', [
            'dedupe_key' => "renewal.reminder.7d:{$subscription->getKey()}:2027-09-08:user:{$member->getKey()}:database",
            'status' => 'queued',
        ]);
    }

    public function test_billing_notification_retries_with_backoff(): void
    {
        $user = User::factory()->create();
        $notification = new AutomatedBillingNotification(
            'payment.approved',
            'Payment approved',
            'Your payment has been approved.',
            ['entity_type' => 'payment', 'entity_id' => 1],
            'payment.approved:1',
        );
        $job = new SendQueuedNotifications($user, $notification, ['database']);

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff());
    }

    public function test_house_billing_event_notifies_active_members_once(): void
    {
        Notification::fake();

        $house = House::create(['code' => 'HOUSE-NOTIFY-2', 'name' => 'Event House']);
        $member = User::factory()->create(['legacy_role' => 'member', 'is_active' => true]);
        setPermissionsTeamId($house->getKey());
        $role = Role::query()->create([
            'name' => 'Billing Member',
            'guard_name' => 'web',
            'house_id' => $house->getKey(),
        ]);
        $member->assignRole($role);
        setPermissionsTeamId(null);

        $service = app(NotificationService::class);
        $params = [
            'house' => $house,
            'type' => 'payment.approved',
            'title' => 'Payment approved',
            'message' => 'Your payment has been approved.',
            'data' => ['entity_type' => 'payment', 'entity_id' => 42],
            'dedupeKey' => 'payment.approved:42',
        ];

        $service->notifyHouseMembers(
            $params['house'],
            $params['type'],
            $params['title'],
            $params['message'],
            $params['data'],
            $params['dedupeKey'],
        );
        $service->notifyHouseMembers(
            $params['house'],
            $params['type'],
            $params['title'],
            $params['message'],
            $params['data'],
            $params['dedupeKey'],
        );

        $this->assertSame(
            2,
            NotificationDelivery::query()
                ->where('notification_type', 'payment.approved')
                ->count(),
        );
    }

    public function test_house_billing_event_notifies_each_active_member_but_not_inactive_members(): void
    {
        Notification::fake();

        $house = House::create(['code' => 'HOUSE-NOTIFY-3', 'name' => 'Multi Member House']);
        $role = Role::query()->create([
            'name' => 'Billing Member',
            'guard_name' => 'web',
            'house_id' => $house->getKey(),
        ]);

        $members = User::factory()->count(2)->create([
            'legacy_role' => 'member',
            'is_active' => true,
        ]);
        $inactiveMember = User::factory()->create([
            'legacy_role' => 'member',
            'is_active' => false,
        ]);

        setPermissionsTeamId($house->getKey());
        $members->each(fn (User $member) => $member->assignRole($role));
        $inactiveMember->assignRole($role);
        setPermissionsTeamId(null);

        $service = app(NotificationService::class);
        $data = ['entity_type' => 'payment', 'entity_id' => 77];

        $service->notifyHouseMembers(
            $house,
            'payment.approved',
            'Payment approved',
            'Your payment has been approved.',
            $data,
            'payment.approved:77',
        );
        $service->notifyHouseMembers(
            $house,
            'payment.approved',
            'Payment approved',
            'Your payment has been approved.',
            $data,
            'payment.approved:77',
        );

        foreach ($members as $member) {
            $this->assertSame(
                2,
                NotificationDelivery::query()
                    ->where('notification_type', 'payment.approved')
                    ->where('user_id', $member->getKey())
                    ->count(),
            );
        }

        $this->assertSame(
            0,
            NotificationDelivery::query()->where('user_id', $inactiveMember->getKey())->count(),
        );
        $this->assertSame(
            4,
            NotificationDelivery::query()->where('notification_type', 'payment.approved')->count(),
        );
    }

    public function test_notification_routes_require_authentication(): void
    {
        $this->getJson('/api/house/notifications')->assertUnauthorized();
        $this->postJson('/api/house/notifications/read-all')->assertUnauthorized();
    }
}
