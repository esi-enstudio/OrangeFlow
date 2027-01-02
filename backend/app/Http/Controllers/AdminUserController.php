<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateAvatarRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\House;
use App\Models\Scopes\UserHouseScope;
use App\Models\User;
use App\Services\AvatarService;
use App\Services\LoginOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Role;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly LoginOtpService $otp,
        private readonly AvatarService $avatars,
    ) {}

    public function index(): JsonResponse
    {
        $users = User::query()
            ->withoutGlobalScope(UserHouseScope::class)
            ->where('legacy_role', '!=', 'super_admin')
            ->with('teams')
            ->orderBy('name')
            ->get()
            ->map(fn (User $user): array => $this->userPayload($user))
            ->values();

        return response()->json(['users' => $users]);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($validated): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['password'],
            ]);

            if (filled($validated['house_id'] ?? null) && filled($validated['role_id'] ?? null)) {
                $house = House::query()->findOrFail($validated['house_id']);
                $role = Role::query()
                    ->where('house_id', $house->getTenantKey())
                    ->where('guard_name', 'web')
                    ->findOrFail($validated['role_id']);
                $previousTeamId = getPermissionsTeamId();

                try {
                    setPermissionsTeamId($house->getTenantKey());
                    $user->unsetRelation('roles')->unsetRelation('permissions');
                    $user->assignRole($role);
                } finally {
                    setPermissionsTeamId($previousTeamId);
                    $user->unsetRelation('roles')->unsetRelation('permissions');
                }
            }

            return $user;
        });

        $user->load('teams');

        return response()->json(['user' => $this->userPayload($user)], 201);
    }

    public function update(UpdateUserRequest $request, string $user): JsonResponse
    {
        $account = $this->manageableUser($user);
        $validated = $request->validated();

        if (array_key_exists('name', $validated)) {
            $account->name = $validated['name'];
        }

        if (array_key_exists('email', $validated)) {
            $account->email = $validated['email'];
        }

        if (array_key_exists('phone', $validated)) {
            $account->phone = $validated['phone'];
        }

        $emailChanged = $account->isDirty('email');
        $passwordChanged = filled($validated['password'] ?? null);
        $statusChanged = false;

        if (array_key_exists('is_active', $validated)) {
            $account->is_active = (bool) $validated['is_active'];
            $statusChanged = $account->isDirty('is_active');

            if ($statusChanged && ! $account->is_active) {
                $account->remember_token = Str::random(60);
            }
        }

        if ($passwordChanged) {
            $account->password = $validated['password'];
            $account->remember_token = Str::random(60);
        }

        $account->save();

        if ($emailChanged || $passwordChanged || $statusChanged) {
            $this->otp->invalidateForUser($account);
        }

        $account->load('teams');

        return response()->json(['user' => $this->userPayload($account)]);
    }

    public function updateAvatar(UpdateAvatarRequest $request, string $user): JsonResponse
    {
        $account = $this->manageableUser($user);

        try {
            $this->avatars->store($account, $request->file('avatar'));
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'avatar' => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        }

        return response()->json(['user' => $this->userPayload($account->refresh()->load('teams'))]);
    }

    public function destroyAvatar(string $user): JsonResponse
    {
        $account = $this->manageableUser($user);
        $this->avatars->delete($account);

        return response()->json(['user' => $this->userPayload($account->refresh()->load('teams'))]);
    }

    public function destroy(string $user): Response
    {
        $account = $this->manageableUser($user);

        $this->otp->invalidateForUser($account);
        $this->avatars->delete($account);
        $account->delete();

        return response()->noContent();
    }

    private function manageableUser(string $userId): User
    {
        return User::query()
            ->withoutGlobalScope(UserHouseScope::class)
            ->where('legacy_role', '!=', 'super_admin')
            ->whereKey($userId)
            ->firstOrFail();
    }

    /**
     * @return array{
     *     id: int|string,
     *     name: string,
     *     email: string,
     *     phone: string|null,
     *     avatar_url: string|null,
     *     is_active: bool,
     *     houses: list<array{id: string, name: string}>,
     *     created_at: string|null
     * }
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_url' => $user->avatarUrl(),
            'is_active' => $user->isActive(),
            'houses' => $user->teams
                ->sortBy('name')
                ->map(fn (House $house): array => [
                    'id' => (string) $house->getKey(),
                    'name' => $house->name,
                ])
                ->values()
                ->all(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
