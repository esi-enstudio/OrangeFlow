<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\SyncRolePermissionsRequest;
use App\Models\House;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AdminRoleController extends Controller
{
    public function index(House $house): JsonResponse
    {
        $roles = Role::query()
            ->where('house_id', $house->getTenantKey())
            ->where('guard_name', 'web')
            ->with('permissions:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role): array => $this->rolePayload($role))
            ->values();

        return response()->json(['roles' => $roles]);
    }

    public function store(StoreRoleRequest $request, House $house): JsonResponse
    {
        $validated = $request->validated();
        $role = DB::transaction(function () use ($validated, $house): Role {
            $role = Role::create([
                'house_id' => $house->getTenantKey(),
                'name' => $validated['name'],
                'guard_name' => 'web',
            ]);
            $role->syncPermissions($this->permissions($validated['permission_ids'] ?? []));

            return $role->load('permissions:id,name');
        });

        return response()->json(['role' => $this->rolePayload($role)], 201);
    }

    public function update(StoreRoleRequest $request, House $house, string $role): JsonResponse
    {
        $role = $this->houseRole($house, $role);
        $validated = $request->validated();

        abort_if(
            $role->name === 'member'
                && array_key_exists('name', $validated)
                && $validated['name'] !== 'member',
            422,
            'The default member role cannot be renamed.',
        );

        DB::transaction(function () use ($role, $validated): void {
            if (array_key_exists('name', $validated)) {
                $role->name = $validated['name'];
                $role->save();
            }

            if (array_key_exists('permission_ids', $validated)) {
                $role->syncPermissions($this->permissions($validated['permission_ids']));
            }
        });

        return response()->json([
            'role' => $this->rolePayload($role->load('permissions:id,name')),
        ]);
    }

    public function syncPermissions(
        SyncRolePermissionsRequest $request,
        House $house,
        string $role,
    ): JsonResponse {
        $role = $this->houseRole($house, $role);
        $permissions = $this->permissions($request->validated('permission_ids'));

        $role->syncPermissions($permissions);

        return response()->json([
            'role' => $this->rolePayload($role->load('permissions:id,name')),
        ]);
    }

    public function destroy(House $house, string $role): Response
    {
        $role = $this->houseRole($house, $role);
        abort_if($role->name === 'member', 422, 'The default member role cannot be deleted.');
        abort_if(
            $role->users()->exists(),
            422,
            'A role assigned to House members cannot be deleted.',
        );

        $role->delete();

        return response()->noContent();
    }

    private function houseRole(House $house, string $roleId): Role
    {
        return Role::query()
            ->where('house_id', $house->getTenantKey())
            ->where('guard_name', 'web')
            ->whereKey($roleId)
            ->firstOrFail();
    }

    /**
     * @param  list<int>  $permissionIds
     * @return Collection<int, Permission>
     */
    private function permissions(array $permissionIds): Collection
    {
        return Permission::query()
            ->where('guard_name', 'web')
            ->whereKey($permissionIds)
            ->get();
    }

    /**
     * @return array{id: int|string, name: string, permissions: list<array{id: int|string, name: string}>}
     */
    private function rolePayload(Role $role): array
    {
        return [
            'id' => $role->getKey(),
            'name' => $role->name,
            'permissions' => $role->permissions
                ->sortBy('name')
                ->map(fn (Permission $permission): array => [
                    'id' => $permission->getKey(),
                    'name' => $permission->name,
                ])
                ->values()
                ->all(),
        ];
    }
}
