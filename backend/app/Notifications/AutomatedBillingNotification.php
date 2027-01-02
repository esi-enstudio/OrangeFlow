<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AutomatedBillingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Retry failed deliveries with a growing delay before marking them failed.
     */
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly string $notificationType,
        public readonly string $title,
        public readonly string $message,
        public readonly array $data = [],
        public readonly ?string $dedupeKey = null,
        public readonly array $channels = ['database', 'mail'],
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title)
            ->greeting($this->title)
            ->line($this->message)
            ->line('You can view full billing details in OrangeFlow.');

        if (isset($this->data['action_url']) && is_string($this->data['action_url'])) {
            $mail->action('View in OrangeFlow', $this->data['action_url']);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return array_merge([
            'type' => $this->notificationType,
            'title' => $this->title,
            'message' => $this->message,
            'dedupe_key' => $this->dedupeKey,
        ], $this->data);
    }
}
