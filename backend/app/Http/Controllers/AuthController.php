<?php

namespace App\Http\Controllers;

use App\Exceptions\AccountDeactivatedException;
use App\Exceptions\LoginOtpAccountBlockedException;
use App\Exceptions\LoginOtpDeliveryException;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RequestPasswordResetRequest;
use App\Http\Requests\ResendLoginOtpRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Requests\UpdateLoginOtpSettingRequest;
use App\Http\Requests\VerifyLoginOtpRequest;
use App\Models\User;
use App\Services\LoginOtpService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * A valid bcrypt hash used to equalize password-check timing for unknown emails.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$Zpt4u6ICWS8FjxDqiOf4nOZua18pVTHZ1TjoLFGad65qCIa0kE5ki';

    public function login(LoginRequest $request, LoginOtpService $otp): JsonResponse
    {
        $credentials = $request->validated();
        $identifier = trim($credentials['email']);
        $user = User::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('email', $identifier)
                    ->orWhere('phone', $identifier);
            })
            ->first();
        $validPassword = Hash::check(
            $credentials['password'],
            $user?->password ?? self::DUMMY_PASSWORD_HASH,
        );

        if ($user === null || ! $validPassword) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->isActive()) {
            return $this->deactivatedResponse();
        }

        if ($user->isOtpBlocked()) {
            return $this->blockedResponse();
        }

        if ($user->login_otp_enabled) {
            try {
                $challengeId = $otp->issue($user, $request->boolean('remember'));
            } catch (AccountDeactivatedException) {
                return $this->deactivatedResponse();
            } catch (LoginOtpAccountBlockedException) {
                return $this->blockedResponse();
            } catch (LoginOtpDeliveryException) {
                return response()->json([
                    'message' => 'Unable to deliver the sign-in code right now. Please try again later.',
                ], 503);
            }

            return response()->json([
                'otp_required' => true,
                'challenge_id' => $challengeId,
                'email' => $user->email,
            ], 202);
        }

        return $this->authenticate($request, $user, $request->boolean('remember'));
    }

    public function verify(VerifyLoginOtpRequest $request, LoginOtpService $otp): JsonResponse
    {
        try {
            $verification = $otp->verify(
                $request->validated('challenge_id'),
                $request->validated('code'),
            );
        } catch (AccountDeactivatedException) {
            return $this->deactivatedResponse();
        } catch (LoginOtpAccountBlockedException) {
            return $this->blockedResponse();
        }

        return $this->authenticate(
            $request,
            $verification['user'],
            $verification['remember'],
        );
    }

    public function resend(ResendLoginOtpRequest $request, LoginOtpService $otp): JsonResponse
    {
        try {
            $otp->resend($request->validated('challenge_id'));
        } catch (AccountDeactivatedException) {
            return $this->deactivatedResponse();
        } catch (LoginOtpAccountBlockedException) {
            return $this->blockedResponse();
        } catch (LoginOtpDeliveryException) {
            return response()->json([
                'message' => 'Unable to deliver the sign-in code right now. Please try again later.',
            ], 503);
        }

        return response()->json(['message' => 'A new sign-in code was sent.']);
    }

    public function sendPasswordResetLink(RequestPasswordResetRequest $request): JsonResponse
    {
        Password::sendResetLink($request->validated());

        return response()->json([
            'message' => 'If an account exists for that email, a password reset link will be sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request, LoginOtpService $otp): JsonResponse
    {
        $status = Password::reset(
            $request->validated(),
            function (User $user, string $password) use ($otp): void {
                $otp->invalidateForUser($user);
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => ['This password reset link is invalid or expired.'],
            ]);
        }

        return response()->json(['message' => 'Password updated.']);
    }

    public function updateLoginOtpSetting(
        UpdateLoginOtpSettingRequest $request,
        LoginOtpService $otp,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $user = $otp->updateSetting($user, $request->boolean('enabled'));

        return response()->json([
            'login_otp_enabled' => $user->login_otp_enabled,
        ]);
    }

    private function authenticate(Request $request, User $user, bool $remember): JsonResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        return response()->json(['user' => $user->toAuthPayload()]);
    }

    private function blockedResponse(): JsonResponse
    {
        return response()->json([
            'message' => LoginOtpAccountBlockedException::MESSAGE,
        ], 423);
    }

    private function deactivatedResponse(): JsonResponse
    {
        return response()->json([
            'message' => AccountDeactivatedException::MESSAGE,
        ], 403);
    }
}
