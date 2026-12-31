<?php

use App\Http\Controllers\AdminHouseController;
use App\Http\Controllers\AdminHouseMemberController;
use App\Http\Controllers\AdminPermissionController;
use App\Http\Controllers\AdminRoleController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HouseContextController;
use App\Http\Controllers\OtpBlockedAccountController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectLogoController;
use App\Http\Middleware\EnsureOtpAccountNotBlocked;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'orangeflow-api',
    ]);
});

Route::get('/branding', [ProjectLogoController::class, 'show'])
    ->middleware('throttle:120,1,branding');

Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:60,1,house-context'])
    ->prefix('house/context')
    ->group(function () {
        Route::get('/', [HouseContextController::class, 'show']);
        Route::put('/', [HouseContextController::class, 'update']);
    });

Route::prefix('auth')->group(function () {
    Route::get('/session', function (Request $request) {
        $user = Auth::guard('web')->user();

        if ($user && (! $user->isActive() || $user->isOtpBlocked())) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $user = null;
        }

        return response()->json([
            'user' => $user?->toAuthPayload(),
        ]);
    })->middleware('throttle:120,1,auth-session');

    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:3,1,login');
    Route::post('/login/verify', [AuthController::class, 'verify'])->middleware('throttle:10,1,login-otp-verify');
    Route::post('/login/resend', [AuthController::class, 'resend'])->middleware('throttle:3,1,login-otp-resend');

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:10,1,login-otp-setting'])->patch(
        '/login-otp-setting',
        [AuthController::class, 'updateLoginOtpSetting'],
    );

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:120,1,auth-user'])->get('/user', function (Request $request) {
        return response()->json([
            'user' => $request->user()->toAuthPayload(),
        ]);
    });

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, 'throttle:30,1,auth-logout'])->post('/logout', function (Request $request) {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    });
});

Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:60,1,profile'])
    ->prefix('profile')
    ->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::patch('/', [ProfileController::class, 'update'])->middleware('throttle:20,1,profile-update');
        Route::put('/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:5,1,profile-password');
        Route::post('/avatar', [ProfileController::class, 'updateAvatar'])->middleware('throttle:10,1,profile-avatar');
        Route::delete('/avatar', [ProfileController::class, 'destroyAvatar'])->middleware('throttle:10,1,profile-avatar');
    });

Route::middleware([
    'auth:sanctum',
    EnsureUserIsActive::class,
    EnsureOtpAccountNotBlocked::class,
    EnsureSuperAdmin::class,
    'throttle:60,1,admin',
])->prefix('admin')->group(function () {
    Route::get('/houses', [AdminHouseController::class, 'index']);
    Route::post('/houses', [AdminHouseController::class, 'store']);
    Route::get('/houses/{house}', [AdminHouseController::class, 'show']);
    Route::patch('/houses/{house}', [AdminHouseController::class, 'update']);
    Route::get('/houses/{house}/members', [AdminHouseMemberController::class, 'index']);
    Route::put('/houses/{house}/members/{user}', [AdminHouseMemberController::class, 'store']);
    Route::delete('/houses/{house}/members/{user}', [AdminHouseMemberController::class, 'destroy']);
    Route::put('/houses/{house}/members/{user}/access', [AdminHouseMemberController::class, 'syncAccess']);
    Route::get('/houses/{house}/roles', [AdminRoleController::class, 'index']);
    Route::post('/houses/{house}/roles', [AdminRoleController::class, 'store']);
    Route::patch('/houses/{house}/roles/{role}', [AdminRoleController::class, 'update']);
    Route::put('/houses/{house}/roles/{role}/permissions', [AdminRoleController::class, 'syncPermissions']);
    Route::delete('/houses/{house}/roles/{role}', [AdminRoleController::class, 'destroy']);
    Route::get('/permissions', [AdminPermissionController::class, 'index']);
    Route::post('/permissions', [AdminPermissionController::class, 'store']);
    Route::patch('/permissions/{permission}', [AdminPermissionController::class, 'update']);
    Route::delete('/permissions/{permission}', [AdminPermissionController::class, 'destroy']);
    Route::get('/users', [AdminUserController::class, 'index']);
    Route::post('/users', [AdminUserController::class, 'store']);
    Route::patch('/users/{user}', [AdminUserController::class, 'update']);
    Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
    Route::post('/users/{user}/avatar', [AdminUserController::class, 'updateAvatar'])->middleware('throttle:10,1,admin-user-avatar');
    Route::delete('/users/{user}/avatar', [AdminUserController::class, 'destroyAvatar'])->middleware('throttle:10,1,admin-user-avatar');
    Route::get('/blocked-users', [OtpBlockedAccountController::class, 'index']);
    Route::post('/users/{user}/unblock', [OtpBlockedAccountController::class, 'unblock']);
    Route::post('/project-logo', [ProjectLogoController::class, 'store'])->middleware('throttle:5,1,admin-project-logo');
});
