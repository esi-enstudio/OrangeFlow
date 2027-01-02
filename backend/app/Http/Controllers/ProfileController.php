<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAvatarRequest;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\User;
use App\Services\AvatarService;
use App\Services\LoginOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProfileController extends Controller
{
    public function __construct(
        private readonly AvatarService $avatars,
        private readonly LoginOtpService $otp,
    ) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($user);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->fill($request->validated());
        $loginIdentifierChanged = $user->isDirty(['email', 'phone']);
        $user->save();

        if ($loginIdentifierChanged) {
            $this->otp->invalidateForUser($user);
        }

        return $this->respond($user);
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->password = $request->validated('password');
        $user->remember_token = Str::random(60);
        $user->save();

        // Other devices are signed out by the password hash session check.
        $this->otp->invalidateForUser($user);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json(['message' => 'Password updated.']);
    }

    public function updateAvatar(UpdateAvatarRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $this->avatars->store($user, $request->file('avatar'));
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'avatar' => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        }

        return $this->respond($user);
    }

    public function destroyAvatar(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->avatars->delete($user);

        return $this->respond($user);
    }

    private function respond(User $user): JsonResponse
    {
        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->legacy_role,
                'roles' => $user->rolesForActiveHouse(),
                'avatar_url' => $user->avatarUrl(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
        ]);
    }
}
