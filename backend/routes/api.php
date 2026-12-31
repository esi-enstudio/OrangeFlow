<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\OtpBlockedAccountController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectLogoController;
use App\Http\Middleware\EnsureOtpAccountNotBlocked;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'orangeflow-api',
    ]);
});

Route::get('/branding', [ProjectLogoController::class, 'show']);

Route::prefix('auth')->group(function () {
    Route::get('/session', function (Request $request) {
        $user = Auth::guard('web')->user();

        if ($user?->isOtpBlocked()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $user = null;
        }

        return response()->json([
            'user' => $user?->toAuthPayload(),
        ]);
    });

    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:3,1,login');
    Route::post('/login/verify', [AuthController::class, 'verify'])->middleware('throttle:10,1,login-otp-verify');
    Route::post('/login/resend', [AuthController::class, 'resend'])->middleware('throttle:3,1,login-otp-resend');

    Route::middleware(['auth:sanctum', EnsureOtpAccountNotBlocked::class])->patch(
        '/login-otp-setting',
        [AuthController::class, 'updateLoginOtpSetting'],
    );

    Route::middleware(['auth:sanctum', EnsureOtpAccountNotBlocked::class])->get('/user', function (Request $request) {
        return response()->json([
            'user' => $request->user()->toAuthPayload(),
        ]);
    });

    Route::middleware('auth:sanctum')->post('/logout', function (Request $request) {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    });
});

Route::middleware(['auth:sanctum', EnsureOtpAccountNotBlocked::class])->prefix('profile')->group(function () {
    Route::get('/', [ProfileController::class, 'show']);
    Route::patch('/', [ProfileController::class, 'update']);
    Route::put('/password', [ProfileController::class, 'updatePassword']);
    Route::post('/avatar', [ProfileController::class, 'updateAvatar']);
    Route::delete('/avatar', [ProfileController::class, 'destroyAvatar']);
});

Route::middleware([
    'auth:sanctum',
    EnsureOtpAccountNotBlocked::class,
    EnsureSuperAdmin::class,
])->prefix('admin')->group(function () {
    Route::get('/blocked-users', [OtpBlockedAccountController::class, 'index']);
    Route::post('/users/{user}/unblock', [OtpBlockedAccountController::class, 'unblock']);
    Route::post('/project-logo', [ProjectLogoController::class, 'store']);
});
