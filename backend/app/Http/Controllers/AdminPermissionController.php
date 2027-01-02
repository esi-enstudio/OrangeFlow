<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

class AdminPermissionController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'module' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['all', 'active', 'inactive'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Permission::query()->where('guard_name', 'web');

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(COALESCE(display_name, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%']);
            });
        }
        if (! empty($validated['module'])) {
            $query->where('module', $validated['module']);
        }
        if (($validated['status'] ?? 'all') === 'active') {
            $query->where('is_active', true);
        } elseif (($validated['status'] ?? 'all') === 'inactive') {
            $query->where('is_active', false);
        }

        $permissions = $query
            ->orderByRaw('COALESCE(module, \'\')')
            ->orderBy('name')
            ->paginate((int) ($validated['per_page'] ?? 10))
            ->withQueryString();

        return response()->json([
            'permissions' => $permissions->getCollection()
                ->map(fn (Permission $permission): array => $this->permissionPayload($permission))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $permissions->currentPage(),
                'per_page' => $permissions->perPage(),
                'total' => $permissions->total(),
                'last_page' => $permissions->lastPage(),
                'from' => $permissions->firstItem(),
                'to' => $permissions->lastItem(),
            ],
            'filters' => [
                'modules' => Permission::query()
                    ->where('guard_name', 'web')
                    ->whereNotNull('module')
                    ->where('module', '!=', '')
                    ->distinct()
                    ->orderBy('module')
                    ->pluck('module')
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function show(string $permission): JsonResponse
    {
        $permission = $this->webPermission($permission);

        return response()->json([
            'permission' => $this->permissionPayload($permission, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('permissions', 'name')->where('guard_name', 'web')],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'module' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $permission = Permission::create([
            'name' => $validated['name'],
            'guard_name' => 'web',
        ]);
        $permission->display_name = $validated['display_name'] ?? null;
        $permission->module = $validated['module'] ?? null;
        $permission->description = $validated['description'] ?? null;
        $permission->is_active = $validated['is_active'] ?? true;
        $permission->save();
        $this->clearPermissionCache();
        $this->auditLog->record(
            'permission.created',
            $permission,
            [],
            $this->permissionAuditValues($permission),
            $request->user(),
        );

        return response()->json(['permission' => $this->permissionPayload($permission)], 201);
    }

    public function update(Request $request, string $permission): JsonResponse
    {
        $permission = $this->webPermission($permission);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'module' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('name', $validated) && $validated['name'] !== $permission->name) {
            throw ValidationException::withMessages([
                'name' => ['The permission key is immutable after creation.'],
            ]);
        }
        $oldValues = $this->permissionAuditValues($permission);
        foreach (['display_name', 'module', 'description', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $permission->{$field} = $validated[$field];
            }
        }
        $changedOld = [];
        $changedNew = [];
        $permission->save();
        $this->clearPermissionCache();
        $newValues = $this->permissionAuditValues($permission);
        foreach ($newValues as $key => $value) {
            if (($oldValues[$key] ?? null) !== $value) {
                $changedOld[$key] = $oldValues[$key] ?? null;
                $changedNew[$key] = $value;
            }
        }
        if ($changedNew !== []) {
            $this->auditLog->record(
                'permission.updated',
                $permission,
                $changedOld,
                $changedNew,
                $request->user(),
            );
        }

        return response()->json(['permission' => $this->permissionPayload($permission)]);
    }

    public function destroy(Request $request, string $permission): Response|JsonResponse
    {
        $permission = $this->webPermission($permission);
        $usage = $this->usage($permission);
        if ($usage['role_count'] > 0 || $usage['direct_user_count'] > 0) {
            return response()->json([
                'message' => 'This permission cannot be deleted because it is currently in use.',
                'usage' => $usage,
            ], 422);
        }

        $oldValues = $this->permissionAuditValues($permission);
        $permission->delete();
        $this->clearPermissionCache();
        $this->auditLog->record(
            'permission.deleted',
            $permission,
            $oldValues,
            [],
            $request->user(),
        );

        return response()->noContent();
    }

    private function webPermission(string $permissionId): Permission
    {
        return Permission::query()
            ->where('guard_name', 'web')
            ->whereKey($permissionId)
            ->firstOrFail();
    }

    private function clearPermissionCache(): void
    {
        Cache::store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    /**
     * @return array<string, mixed>
     */
    private function permissionAuditValues(Permission $permission): array
    {
        return [
            'name' => $permission->name,
            'display_name' => $permission->display_name,
            'module' => $permission->module,
            'description' => $permission->description,
            'guard_name' => $permission->guard_name,
            'is_active' => (bool) $permission->is_active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function permissionPayload(Permission $permission, bool $includeUsage = false): array
    {
        $payload = [
            'id' => $permission->getKey(),
            'name' => $permission->name,
            'display_name' => $permission->display_name,
            'module' => $permission->module,
            'description' => $permission->description,
            'guard_name' => $permission->guard_name,
            'is_active' => (bool) $permission->is_active,
        ];

        if ($includeUsage) {
            $usage = $this->usage($permission);
            $payload['role_usage_count'] = $usage['role_count'];
            $payload['direct_user_usage_count'] = $usage['direct_user_count'];
        }

        return $payload;
    }

    /**
     * @return array{role_count: int, direct_user_count: int}
     */
    private function usage(Permission $permission): array
    {
        return [
            'role_count' => (int) DB::table('role_has_permissions')
                ->where('permission_id', $permission->getKey())
                ->distinct()
                ->count('role_id'),
            'direct_user_count' => (int) DB::table('model_has_permissions')
                ->where('permission_id', $permission->getKey())
                ->where('model_type', User::class)
                ->distinct()
                ->count('user_id'),
        ];
    }
}
