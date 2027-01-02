<?php

namespace App\Services;

use App\Models\House;
use App\Models\NotificationDelivery;
use App\Notifications\AutomatedBillingNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class NotificationService
{
    public function notifyHouseMembers(
        House $house,
        string $notificationType,
        string $title,
        string $message,
        array $data = [],
        ?string $dedupeKey = null,
    ): int {
        $sent = 0;
        $members = $house->members()
            ->where('users.is_active', true)
            ->get();

        foreach ($members as $member) {
            // Deduplicate per recipient so every active member gets one delivery.
            $memberDedupeKey = $dedupeKey !== null
                ? $dedupeKey.':user:'.$member->getKey()
                : null;

            if ($this->sendOnce(
                $member,
                $notificationType,
                $title,
                $message,
                $data,
                $memberDedupeKey,
                $house,
            )) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendOnce(
        object $notifiable,
        string $notificationType,
        string $title,
        string $message,
        array $data = [],
        ?string $dedupeKey = null,
        ?House $house = null,
        array $channels = ['database', 'mail'],
    ): bool {
        $baseKey = $dedupeKey ?? implode(':', [
            $notificationType,
            $entityType = (string) ($data['entity_type'] ?? 'event'),
            (string) ($data['entity_id'] ?? spl_object_id($notifiable)),
        ]);

        $shouldDispatch = false;
        $dispatched = false;

        foreach ($channels as $channel) {
            if (! in_array($channel, ['database', 'mail'], true)) {
                continue;
            }

            $channelKey = $baseKey.':'.$channel;

            DB::transaction(function () use (
                &$shouldDispatch,
                $channel,
                $channelKey,
                $house,
                $notifiable,
                $notificationType,
                $data,
            ): void {
                $delivery = NotificationDelivery::query()
                    ->where('dedupe_key', $channelKey)
                    ->lockForUpdate()
                    ->first();

                if ($delivery !== null) {
                    if ($delivery->status === 'sent' || $delivery->status === 'queued') {
                        return;
                    }

                    $delivery->markQueued();
                    $shouldDispatch = true;

                    return;
                }

                NotificationDelivery::create([
                    'dedupe_key' => $channelKey,
                    'house_id' => $house?->getKey(),
                    'user_id' => $notifiable instanceof Model && $notifiable->getKey() !== null
                        ? (int) $notifiable->getKey()
                        : null,
                    'notification_type' => $notificationType,
                    'entity_type' => $data['entity_type'] ?? null,
                    'entity_id' => isset($data['entity_id']) ? (int) $data['entity_id'] : null,
                    'channel' => $channel,
                    'status' => 'queued',
                    'attempts' => 1,
                    'queued_at' => now(),
                ]);
                $shouldDispatch = true;
            });

            if ($shouldDispatch) {
                Notification::send(
                    $notifiable,
                    new AutomatedBillingNotification(
                        $notificationType,
                        $title,
                        $message,
                        $data,
                        $baseKey,
                        [$channel],
                    ),
                );

                $shouldDispatch = false;
                $dispatched = true;
            }
        }

        return $dispatched;
    }
}
