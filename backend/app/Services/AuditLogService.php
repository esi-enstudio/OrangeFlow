<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\House;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AuditLogService
{
    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function record(
        string $event,
        ?Model $subject,
        array $oldValues = [],
        array $newValues = [],
        ?User $actor = null,
        ?string $reason = null,
        ?string $houseId = null,
    ): ActivityLog {
        $house = tenant();
        $subjectHouseId = null;
        if ($subject !== null && isset($subject->house_id)) {
            $subjectHouseId = (string) $subject->house_id;
        }

        return ActivityLog::create([
            'user_id' => $actor?->getKey(),
            'event' => $event,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'old_values' => $oldValues === [] ? null : $oldValues,
            'new_values' => $newValues === [] ? null : $newValues,
            'ip_address' => request()->ip(),
            'house_id' => $houseId
                ?? ($subject instanceof House
                    ? (string) $subject->getKey()
                    : ($subjectHouseId !== null
                        ? $subjectHouseId
                        : ($house instanceof House ? (string) $house->getTenantKey() : null))),
            'reason' => $reason,
        ]);
    }
}
