<?php

namespace App\Services;

use App\Models\House;
use App\Models\User;
use Spatie\Permission\Models\Permission;

class EffectiveAccessService
{
    /**
     * @return array{allowed: bool, reason: string}
     */
    public function check(User $user, string $permission, ?House $house = null, ?string $feature = null): array
    {
        if (! $user->isActive()) {
            return ['allowed' => false, 'reason' => 'account_inactive'];
        }
        if ($user->isSuperAdmin()) {
            return ['allowed' => false, 'reason' => 'house_permission_required'];
        }

        $house ??= tenant() instanceof House ? tenant() : null;
        if (! $house instanceof House) {
            $teamId = getPermissionsTeamId();
            if ($teamId !== null) {
                $house = House::query()->find($teamId);
            }
        }
        if (! $house instanceof House || ! $house->isActive() || $house->archived_at !== null) {
            return ['allowed' => false, 'reason' => 'house_inactive'];
        }

        if (! $house->members()->whereKey($user->getKey())->exists()) {
            return ['allowed' => false, 'reason' => 'house_membership_missing'];
        }

        if ($feature !== null) {
            $subscription = app(SubscriptionService::class)->activeForHouse($house);
            if ($subscription === null || ! $subscription->hasFeature($feature)) {
                return ['allowed' => false, 'reason' => 'subscription_feature_unavailable'];
            }
        }

        $permissionName = strtolower(trim($permission));
        if ($permissionName === '' || ! Permission::query()
            ->where('guard_name', 'web')
            ->where('name', $permissionName)
            ->where('is_active', true)
            ->exists()) {
            return ['allowed' => false, 'reason' => 'permission_unavailable'];
        }

        $previousTeamId = getPermissionsTeamId();
        try {
            setPermissionsTeamId($house->getTenantKey());
            $user->unsetRelation('roles')->unsetRelation('permissions');

            return $user->hasPermissionTo($permissionName, 'web')
                ? ['allowed' => true, 'reason' => 'granted']
                : ['allowed' => false, 'reason' => 'permission_denied'];
        } finally {
            setPermissionsTeamId($previousTeamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    public function allows(User $user, string $permission, ?House $house = null, ?string $feature = null): bool
    {
        return $this->check($user, $permission, $house, $feature)['allowed'];
    }
}
