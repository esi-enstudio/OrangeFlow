<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\EffectiveAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEffectivePermission
{
    public function __construct(private readonly EffectiveAccessService $access) {}

    public function handle(Request $request, Closure $next, string $permission, ?string $feature = null): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.', 'code' => 'unauthenticated'], 401);
        }

        $result = $this->access->check($user, $permission, null, $feature);
        if (! $result['allowed']) {
            return response()->json([
                'message' => 'You do not have effective access to this resource.',
                'code' => $result['reason'],
            ], 403);
        }

        return $next($request);
    }
}
