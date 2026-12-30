<?php

namespace App\Http\Middleware;

use App\Exceptions\LoginOtpAccountBlockedException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureOtpAccountNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->isOtpBlocked()) {
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'message' => LoginOtpAccountBlockedException::MESSAGE,
            ], 423);
        }

        return $next($request);
    }
}
