<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;

class AdminPermissionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'permissions' => Permission::query()
                ->where('guard_name', 'web')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Permission $permission): array => $this->permissionPayload($permission))
                ->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('permissions', 'name')->where('guard_name', 'web')],
        ]);

        $permission = Permission::create([
            'name' => $validated['name'],
            'guard_name' => 'web',
        ]);
        $this->clearPermissionCache();

        return response()->json(['permission' => $this->permissionPayload($permission)], 201);
    }

    public function update(Request $request, string $permission): JsonResponse
    {
        $permission = $this->webPermission($permission);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('permissions', 'name')
                    ->where('guard_name', 'web')
                    ->ignore($permission->getKey()),
            ],
        ]);

        $permission->name = $validated['name'];
        $permission->save();
        $this->clearPermissionCache();

        return response()->json(['permission' => $this->permissionPayload($permission)]);
    }

    public function destroy(string $permission): Response
    {
        $this->webPermission($permission)->delete();
        $this->clearPermissionCache();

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
     * @return array{id: int|string, name: string}
     */
    private function permissionPayload(Permission $permission): array
    {
        return [
            'id' => $permission->getKey(),
            'name' => $permission->name,
        ];
    }
}
