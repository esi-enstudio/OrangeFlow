<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\House;
use App\Models\Scopes\UserHouseScope;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminMemberController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'house_id' => ['nullable', 'string', Rule::exists('tenants', 'id')->where(fn ($query) => $query->whereNull('archived_at'))],
            'status' => ['nullable', 'string', Rule::in(['all', 'active', 'inactive'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $houseId = $validated['house_id'] ?? null;
        $status = $validated['status'] ?? 'all';
        $perPage = (int) ($validated['per_page'] ?? 10);

        $query = User::query()
            ->withoutGlobalScope(UserHouseScope::class)
            ->where('legacy_role', '!=', 'super_admin')
            ->whereHas('teams')
            ->with('teams');

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%']);
            });
        }

        if ($houseId !== null) {
            $query->whereHas('teams', fn ($builder) => $builder->whereKey($houseId));
        }

        $allUsers = $query->orderBy('name')->get();
        $filteredUsers = $allUsers->filter(function (User $member) use ($houseId, $status): bool {
            return $status === 'all' || $this->membershipStatus($member, $houseId) === $status;
        })->values();

        $page = (int) ($validated['page'] ?? 1);
        $lastPage = max(1, (int) ceil($filteredUsers->count() / $perPage));
        $page = min($page, $lastPage);
        $members = $filteredUsers->forPage($page, $perPage)->values();
        $activeCount = $filteredUsers->filter(fn (User $member): bool => $this->membershipStatus($member, $houseId) === 'active')->count();
        $inactiveCount = $filteredUsers->count() - $activeCount;
        $from = $members->isEmpty() ? null : (($page - 1) * $perPage) + 1;
        $to = $members->isEmpty() ? null : $from + $members->count() - 1;

        return response()->json([
            'members' => $members->map(fn (User $member): array => $this->listPayload($member))->all(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $filteredUsers->count(),
                'last_page' => $lastPage,
                'from' => $from,
                'to' => $to,
            ],
            'counts' => [
                'total' => $filteredUsers->count(),
                'active' => $activeCount,
                'inactive' => $inactiveCount,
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

    public function show(string $user): JsonResponse
    {
        $member = User::query()
            ->withoutGlobalScope(UserHouseScope::class)
            ->where('legacy_role', '!=', 'super_admin')
            ->whereKey($user)
            ->whereHas('teams')
            ->firstOrFail();

        return response()->json([
            'member' => $this->detailPayload($member),
        ]);
    }

    private function membershipStatus(User $member, ?string $houseId = null): string
    {
        if (! $member->isActive()) {
            return 'inactive';
        }

        $houses = $member->teams()
            ->whereNull('archived_at')
            ->get();

        if ($houseId !== null) {
            $houses = $houses->where('id', $houseId);
        }

        return $houses->contains(fn (House $house): bool => $house->isActive()) ? 'active' : 'inactive';
    }

    private function listPayload(User $member): array
    {
        $houses = $member->teams()->whereNull('archived_at')->orderBy('name')->get();
        $roleSummary = [];

        foreach ($houses as $house) {
            $previousTeamId = getPermissionsTeamId();
            try {
                setPermissionsTeamId($house->getTenantKey());
                $member->unsetRelation('roles')->unsetRelation('permissions');
                $roleSummary = [
                    ...$roleSummary,
                    ...$member->getRoleNames()->all(),
                ];
            } finally {
                setPermissionsTeamId($previousTeamId);
                $member->unsetRelation('roles')->unsetRelation('permissions');
            }
        }

        return [
            'id' => $member->getKey(),
            'name' => $member->name,
            'email' => $member->email,
            'phone' => $member->phone,
            'avatar_url' => $member->avatarUrl(),
            'is_active' => $member->isActive(),
            'membership_status' => $this->membershipStatus($member),
            'assigned_house_count' => $houses->count(),
            'roles' => collect($roleSummary)->unique()->sort()->values()->all(),
            'houses' => $houses->map(fn (House $house): array => [
                'id' => (string) $house->getKey(),
                'name' => $house->name,
                'code' => $house->code,
                'is_active' => $house->isActive(),
            ])->values()->all(),
        ];
    }

    private function detailPayload(User $member): array
    {
        $houses = $member->teams()->whereNull('archived_at')->orderBy('name')->get();
        $housePayloads = [];

        foreach ($houses as $house) {
            $previousTeamId = getPermissionsTeamId();
            try {
                setPermissionsTeamId($house->getTenantKey());
                $member->unsetRelation('roles')->unsetRelation('permissions');
                $member->load(['roles.permissions', 'permissions']);

                $roles = $member->roles->pluck('name')->sort()->values()->all();
                $directPermissions = $member->permissions->pluck('name')->sort()->values()->all();
                $effectivePermissions = $member->getAllPermissions()->pluck('name')->sort()->values()->all();
                $membershipStatus = $member->isActive() && $house->isActive() ? 'active' : 'inactive';

                $housePayloads[] = [
                    'id' => (string) $house->getKey(),
                    'name' => $house->name,
                    'code' => $house->code,
                    'is_active' => $house->isActive(),
                    'membership_status' => $membershipStatus,
                    'roles' => $roles,
                    'direct_permissions' => $directPermissions,
                    'effective_permissions' => $effectivePermissions,
                ];
            } finally {
                setPermissionsTeamId($previousTeamId);
                $member->unsetRelation('roles')->unsetRelation('permissions');
            }
        }

        $activity = ActivityLog::query()
            ->where('auditable_type', $member->getMorphClass())
            ->where('auditable_id', (string) $member->getKey())
            ->where('event', 'like', 'house_member.%')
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

        return [
            'id' => $member->getKey(),
            'name' => $member->name,
            'email' => $member->email,
            'phone' => $member->phone,
            'avatar_url' => $member->avatarUrl(),
            'is_active' => $member->isActive(),
            'membership_status' => $this->membershipStatus($member),
            'assigned_house_count' => count($housePayloads),
            'houses' => $housePayloads,
            'activity' => $activity,
        ];
    }
}
