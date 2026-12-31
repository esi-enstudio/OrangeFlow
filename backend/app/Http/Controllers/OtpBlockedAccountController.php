<?php

namespace App\Http\Controllers;

use App\Models\Scopes\UserHouseScope;
use App\Models\User;
use App\Services\LoginOtpService;
use Illuminate\Http\JsonResponse;

class OtpBlockedAccountController extends Controller
{
    public function index(): JsonResponse
    {
        $users = User::query()
            ->withoutGlobalScope(UserHouseScope::class)
            ->where('legacy_role', '!=', 'super_admin')
            ->whereNotNull('otp_blocked_at')
            ->orderBy('otp_blocked_at')
            ->get(['id', 'name', 'email', 'otp_blocked_at'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'blocked_at' => $user->otp_blocked_at?->toIso8601String(),
            ])
            ->values();

        return response()->json(['users' => $users]);
    }

    public function unblock(User $user, LoginOtpService $otp): JsonResponse
    {
        abort_unless(! $user->isSuperAdmin() && $user->isOtpBlocked(), 404);

        $otp->unblock($user);

        return response()->json(['message' => 'Account unblocked.']);
    }
}
