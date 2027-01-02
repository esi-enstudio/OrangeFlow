<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignHouseMemberRequest;
use App\Http\Requests\SyncMemberAccessRequest;
use App\Models\House;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AdminHouseMemberController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    public function index(House $house): JsonResponse
    {
        $members = $house->members()
            ->orderBy('name')
            ->get();
        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($house->getTenantKey());
            $members->each(function (User $member): void {
                $member->unsetRelation('roles')->unsetRelation('permissions');
            });

            return response()->json([
                'members' => $members->map(fn (User $member): array => $this->memberPayload($member))->values(),
            ]);
        } finally {
            setPermissionsTeamId($previousTeamId);
        }
    }

    public function store(AssignHouseMemberRequest $request, House $house, User $user): JsonResponse
    {
        abort_if($user->isSuperAdmin(), 403, 'Central super-admin accounts cannot be House members.');
        $assigned = false;

        DB::transaction(function () use ($house, $user, &$assigned): void {
            if ($house->members()->whereKey($user->getKey())->exists()) {
                return;
            }
            $assigned = true;

            $defaultRole = Role::query()->firstOrCreate([
                'house_id' => $house->getTenantKey(),
                'name' => 'member',
                'guard_name' => 'web',
            ]);
            $previousTeamId = getPermissionsTeamId();

            try {
                setPermissionsTeamId($house->getTenantKey());
                $user->unsetRelation('roles')->unsetRelation('permissions');
                $user->assignRole($defaultRole);
            } finally {
                setPermissionsTeamId($previousTeamId);
                $user->unsetRelation('roles')->unsetRelation('permissions');
            }
        });

        $this->loadMemberAccess($house, $user);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        if ($assigned) {
            $this->auditLog->record(
                'house_member.assigned',
                $user,
                [],
                [
                    'house_id' => (string) $house->getKey(),
                    'house_name' => $house->name,
                    'roles' => $user->roles->pluck('name')->sort()->values()->all(),
                ],
                $request->user(),
                null,
                (string) $house->getKey(),
            );
        }

        return response()->json(['member' => $this->memberPayload($user)]);
    }

    public function destroy(AssignHouseMemberRequest $request, House $house, User $user): Response
    {
        $oldRoles = $this->memberRolesForHouse($house, $user);
        $oldPermissions = $this->memberPermissionsForHouse($house, $user);

        DB::transaction(function () use ($house, $user): void {
            DB::table('house_user')
                ->where('house_id', $house->getTenantKey())
                ->where('user_id', $user->getKey())
                ->where('model_type', User::class)
                ->delete();

            DB::table('model_has_permissions')
                ->where('house_id', $house->getTenantKey())
                ->where('user_id', $user->getKey())
                ->where('model_type', User::class)
                ->delete();
        });

        $user->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->auditLog->record(
            'house_member.removed',
            $user,
            [
                'house_id' => (string) $house->getKey(),
                'house_name' => $house->name,
                'roles' => $oldRoles,
                'direct_permissions' => $oldPermissions,
            ],
            [],
            $request->user(),
            null,
            (string) $house->getKey(),
        );

        return response()->noContent();
    }

    public function syncAccess(
        SyncMemberAccessRequest $request,
        House $house,
        User $user,
    ): JsonResponse {
        abort_if($user->isSuperAdmin(), 403, 'Central super-admin accounts cannot be House members.');
        abort_unless(
            $house->members()->whereKey($user->getKey())->exists(),
            404,
            'The user is not assigned to this House.',
        );

        $validated = $request->validated();
        $roles = Role::query()
            ->where('house_id', $house->getTenantKey())
            ->where('guard_name', 'web')
            ->whereKey($validated['role_ids'])
            ->get();
        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereKey($validated['permission_ids'])
            ->get();
        $oldRoles = $this->memberRolesForHouse($house, $user);
        $oldPermissions = $this->memberPermissionsForHouse($house, $user);

        DB::transaction(function () use ($house, $user, $roles, $permissions): void {
            $previousTeamId = getPermissionsTeamId();

            try {
                setPermissionsTeamId($house->getTenantKey());
                $user->unsetRelation('roles')->unsetRelation('permissions');
                $user->syncRoles($roles);
                $user->syncPermissions($permissions);
            } finally {
                setPermissionsTeamId($previousTeamId);
                $user->unsetRelation('roles')->unsetRelation('permissions');
            }
        });

        $this->loadMemberAccess($house, $user);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->auditLog->record(
            'house_member.access_updated',
            $user,
            [
                'house_id' => (string) $house->getKey(),
                'house_name' => $house->name,
                'roles' => $oldRoles,
                'direct_permissions' => $oldPermissions,
            ],
            [
                'house_id' => (string) $house->getKey(),
                'house_name' => $house->name,
                'roles' => $user->roles->pluck('name')->sort()->values()->all(),
                'direct_permissions' => $user->permissions->pluck('name')->sort()->values()->all(),
            ],
            $request->user(),
            null,
            (string) $house->getKey(),
        );

        return response()->json(['member' => $this->memberPayload($user)]);
    }

    /**
     * @return list<string>
     */
    private function memberRolesForHouse(House $house, User $user): array
    {
        $previousTeamId = getPermissionsTeamId();
        try {
            setPermissionsTeamId($house->getTenantKey());
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->load('roles');

            return $user->roles->pluck('name')->sort()->values()->all();
        } finally {
            setPermissionsTeamId($previousTeamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    /**
     * @return list<string>
     */
    private function memberPermissionsForHouse(House $house, User $user): array
    {
        $previousTeamId = getPermissionsTeamId();
        try {
            setPermissionsTeamId($house->getTenantKey());
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->load('permissions');

            return $user->permissions->pluck('name')->sort()->values()->all();
        } finally {
            setPermissionsTeamId($previousTeamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    private function loadMemberAccess(House $house, User $user): void
    {
        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($house->getTenantKey());
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->load(['roles.permissions', 'permissions']);
        } finally {
            setPermissionsTeamId($previousTeamId);
        }
    }

    /**
     * @return array{id: int|string, name: string, email: string, roles: list<string>, permissions: list<string>}
     */
    private function memberPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->roles->pluck('name')->sort()->values()->all(),
            'permissions' => $user->permissions->pluck('name')->sort()->values()->all(),
        ];
    }
}
