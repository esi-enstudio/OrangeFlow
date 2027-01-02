<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\SyncRolePermissionsRequest;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AdminRoleController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    public function all(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'house_id' => ['nullable', 'string', 'exists:tenants,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Role::query()
            ->whereNotNull('house_id')
            ->where('guard_name', 'web')
            ->with('permissions:id,name');

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%']);
            });
        }
        if (! empty($validated['house_id'])) {
            $query->where('house_id', $validated['house_id']);
        }

        $perPage = (int) ($validated['per_page'] ?? 10);
        $roles = $query->orderBy('name')->paginate($perPage)->withQueryString();

        return response()->json([
            'roles' => $roles->getCollection()->map(fn (Role $role): array => $this->rolePayload($role, true))->values()->all(),
            'meta' => [
                'current_page' => $roles->currentPage(),
                'per_page' => $roles->perPage(),
                'total' => $roles->total(),
                'last_page' => $roles->lastPage(),
                'from' => $roles->firstItem(),
                'to' => $roles->lastItem(),
            ],
            'filters' => [
                'houses' => House::query()
                    ->whereNull('archived_at')
                    ->orderBy('name')
                    ->get(['id', 'name', 'code'])
                    ->map(fn (House $house): array => [
                        'id' => (string) $house->getKey(),
                        'name' => $house->name,
                        'code' => $house->code,
                    ])
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function showById(string $role): JsonResponse
    {
        $roleModel = $this->globalRole($role);
        $roleModel->load('permissions:id,name');

        return response()->json([
            'role' => $this->rolePayload($roleModel, true, true),
        ]);
    }

    public function activityById(string $role): JsonResponse
    {
        $roleModel = $this->globalRole($role);
        $activity = ActivityLog::query()
            ->where('auditable_type', $roleModel->getMorphClass())
            ->where('auditable_id', (string) $roleModel->getKey())
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (ActivityLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'actor' => $log->user === null ? null : [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                ],
                'old_values' => $log->old_values ?? [],
                'new_values' => $log->new_values ?? [],
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json(['activity' => $activity]);
    }

    public function storeAdmin(StoreRoleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $house = House::query()->findOrFail($validated['house_id']);

        $role = DB::transaction(function () use ($validated, $house): Role {
            $role = Role::create([
                'house_id' => $house->getTenantKey(),
                'name' => $validated['name'],
                'guard_name' => 'web',
            ]);
            $role->description = $validated['description'] ?? null;
            $role->save();
            $role->syncPermissions($this->permissions($validated['permission_ids'] ?? []));

            return $role->load('permissions:id,name');
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->auditLog->record(
            'role.created',
            $role,
            [],
            $this->roleAuditValues($role),
            $request->user(),
        );

        return response()->json(['role' => $this->rolePayload($role, true)], 201);
    }

    public function updateAdmin(StoreRoleRequest $request, string $role): JsonResponse
    {
        $roleModel = $this->globalRole($role);
        $validated = $request->validated();
        $oldValues = $this->roleAuditValues($roleModel);

        abort_if(
            $roleModel->name === 'member'
                && array_key_exists('name', $validated)
                && $validated['name'] !== 'member',
            422,
            'The default member role cannot be renamed.',
        );

        DB::transaction(function () use ($roleModel, $validated): void {
            if (array_key_exists('name', $validated)) {
                $roleModel->name = $validated['name'];
            }
            if (array_key_exists('description', $validated)) {
                $roleModel->description = $validated['description'];
            }
            $roleModel->save();
            if (array_key_exists('permission_ids', $validated)) {
                $roleModel->syncPermissions($this->permissions($validated['permission_ids']));
            }
        });

        $roleModel->load('permissions:id,name');
        $newValues = $this->roleAuditValues($roleModel);
        $changedOld = [];
        $changedNew = [];
        foreach ($newValues as $key => $value) {
            if (($oldValues[$key] ?? null) !== $value) {
                $changedOld[$key] = $oldValues[$key] ?? null;
                $changedNew[$key] = $value;
            }
        }
        if ($changedNew !== []) {
            $this->auditLog->record(
                'role.updated',
                $roleModel,
                $changedOld,
                $changedNew,
                $request->user(),
            );
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['role' => $this->rolePayload($roleModel, true)]);
    }

    public function destroyAdmin(Request $request, string $role): Response
    {
        $roleModel = $this->globalRole($role);
        abort_if($roleModel->name === 'member', 422, 'The default member role cannot be deleted.');
        abort_if($roleModel->users()->exists(), 422, 'A role assigned to House members cannot be deleted.');

        $oldValues = $this->roleAuditValues($roleModel);
        $roleModel->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->auditLog->record(
            'role.deleted',
            $roleModel,
            $oldValues,
            [],
            $request->user(),
        );

        return response()->noContent();
    }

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
            $role->description = $validated['description'] ?? null;
            $role->save();
            $role->syncPermissions($this->permissions($validated['permission_ids'] ?? []));

            return $role->load('permissions:id,name');
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->auditLog->record(
            'role.created',
            $role,
            [],
            $this->roleAuditValues($role),
            $request->user(),
        );

        return response()->json(['role' => $this->rolePayload($role)], 201);
    }

    public function update(StoreRoleRequest $request, House $house, string $role): JsonResponse
    {
        $role = $this->houseRole($house, $role);
        $validated = $request->validated();
        $oldValues = $this->roleAuditValues($role);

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
            }
            if (array_key_exists('description', $validated)) {
                $role->description = $validated['description'];
            }
            $role->save();

            if (array_key_exists('permission_ids', $validated)) {
                $role->syncPermissions($this->permissions($validated['permission_ids']));
            }
        });
        $role->load('permissions:id,name');
        $newValues = $this->roleAuditValues($role);
        $changedOld = [];
        $changedNew = [];
        foreach ($newValues as $key => $value) {
            if (($oldValues[$key] ?? null) !== $value) {
                $changedOld[$key] = $oldValues[$key] ?? null;
                $changedNew[$key] = $value;
            }
        }
        if ($changedNew !== []) {
            $this->auditLog->record(
                'role.updated',
                $role,
                $changedOld,
                $changedNew,
                $request->user(),
            );
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json([
            'role' => $this->rolePayload($role),
        ]);
    }

    public function syncPermissions(
        SyncRolePermissionsRequest $request,
        House $house,
        string $role,
    ): JsonResponse {
        $role = $this->houseRole($house, $role);
        $oldValues = $this->roleAuditValues($role);
        $permissions = $this->permissions($request->validated('permission_ids'));

        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role->load('permissions:id,name');
        $this->auditLog->record(
            'role.updated',
            $role,
            $oldValues,
            $this->roleAuditValues($role),
            $request->user(),
        );

        return response()->json([
            'role' => $this->rolePayload($role->load('permissions:id,name')),
        ]);
    }

    public function destroy(Request $request, House $house, string $role): Response
    {
        $role = $this->houseRole($house, $role);
        abort_if($role->name === 'member', 422, 'The default member role cannot be deleted.');
        abort_if(
            $role->users()->exists(),
            422,
            'A role assigned to House members cannot be deleted.',
        );

        $oldValues = $this->roleAuditValues($role);
        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->auditLog->record(
            'role.deleted',
            $role,
            $oldValues,
            [],
            $request->user(),
        );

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

    private function globalRole(string $roleId): Role
    {
        return Role::query()
            ->whereNotNull('house_id')
            ->where('guard_name', 'web')
            ->whereKey($roleId)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function roleAuditValues(Role $role): array
    {
        $role->loadMissing('permissions:id,name');

        return [
            'name' => $role->name,
            'description' => $role->description,
            'house_id' => $role->house_id,
            'permissions' => $role->permissions
                ->sortBy('name')
                ->pluck('name')
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rolePayload(Role $role, bool $includeHouse = false, bool $includeMembers = false): array
    {
        $payload = [
            'id' => $role->getKey(),
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => $role->permissions
                ->sortBy('name')
                ->map(fn (Permission $permission): array => [
                    'id' => $permission->getKey(),
                    'name' => $permission->name,
                ])
                ->values()
                ->all(),
        ];

        if ($includeHouse) {
            $house = House::query()->find($role->house_id);
            $payload['house'] = $house === null ? null : [
                'id' => (string) $house->getKey(),
                'name' => $house->name,
                'code' => $house->code,
            ];
            $payload['assigned_member_count'] = $role->house_id === null
                ? 0
                : (int) DB::table('house_user')
                    ->where('house_id', $role->house_id)
                    ->where('role_id', $role->getKey())
                    ->where('model_type', User::class)
                    ->distinct()
                    ->count('user_id');
        }

        if ($includeMembers) {
            $payload['assigned_members'] = $role->house_id === null
                ? []
                : DB::table('house_user')
                    ->join('users', 'users.id', '=', 'house_user.user_id')
                    ->where('house_user.house_id', $role->house_id)
                    ->where('house_user.role_id', $role->getKey())
                    ->where('house_user.model_type', User::class)
                    ->distinct()
                    ->orderBy('users.name')
                    ->get(['users.id', 'users.name', 'users.email'])
                    ->map(fn ($member): array => [
                        'id' => (int) $member->id,
                        'name' => $member->name,
                        'email' => $member->email,
                    ])
                    ->values()
                    ->all();
        }

        return $payload;
    }
}
