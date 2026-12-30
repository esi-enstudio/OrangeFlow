<?php

use App\Http\Controllers\ProfileController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'orangeflow-api',
    ]);
});

Route::prefix('auth')->group(function () {
    Route::get('/session', function (Request $request) {
        $user = Auth::guard('web')->user();

        return response()->json([
            'user' => $user?->toAuthPayload(),
        ]);
    });

    Route::post('/login', function (Request $request) {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $user = User::where('email', $credentials['email'])->first();
        $validPassword = $user !== null && Hash::check($credentials['password'], $user->password);

        if (! $validPassword || $user->role !== 'super_admin') {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return response()->json([
            'user' => $user->toAuthPayload(),
        ]);
    })->middleware('throttle:3,1');

    Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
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

Route::middleware('auth:sanctum')->prefix('profile')->group(function () {
    Route::get('/', [ProfileController::class, 'show']);
    Route::patch('/', [ProfileController::class, 'update']);
    Route::put('/password', [ProfileController::class, 'updatePassword']);
    Route::post('/avatar', [ProfileController::class, 'updateAvatar']);
    Route::delete('/avatar', [ProfileController::class, 'destroyAvatar']);
});
