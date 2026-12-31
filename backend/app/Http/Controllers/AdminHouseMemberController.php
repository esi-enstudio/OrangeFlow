<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignHouseMemberRequest;
use App\Http\Requests\SyncMemberAccessRequest;
use App\Models\House;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AdminHouseMemberController extends Controller
{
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

        DB::transaction(function () use ($house, $user): void {
            if ($house->members()->whereKey($user->getKey())->exists()) {
                return;
            }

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

        return response()->json(['member' => $this->memberPayload($user)]);
    }

    public function destroy(AssignHouseMemberRequest $request, House $house, User $user): Response
    {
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

        return response()->json(['member' => $this->memberPayload($user)]);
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
