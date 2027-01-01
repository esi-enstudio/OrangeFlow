<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable([
    'dedupe_key',
    'house_id',
    'user_id',
    'notification_type',
    'entity_type',
    'entity_id',
    'channel',
    'status',
    'attempts',
    'queued_at',
    'sent_at',
    'failed_at',
    'error',
])]
class NotificationDelivery extends Model
{
    protected $attributes = [
        'status' => 'queued',
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function markQueued(): bool
    {
        $this->status = 'queued';
        $this->queued_at = now();
        $this->sent_at = null;
        $this->failed_at = null;
        $this->error = null;
        $this->attempts = ((int) $this->attempts) + 1;

        return $this->save();
    }

    public function markSent(): bool
    {
        if ($this->status === 'sent') {
            return true;
        }

        $this->status = 'sent';
        $this->sent_at = now();
        $this->failed_at = null;
        $this->error = null;

        return $this->save();
    }

    public function markFailed(?string $error = null): bool
    {
        $this->status = 'failed';
        $this->failed_at = now();
        $this->error = $error === null ? null : mb_substr($error, 0, 5000);

        return $this->save();
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Notification delivery history cannot be deleted.');
        });
    }
}
