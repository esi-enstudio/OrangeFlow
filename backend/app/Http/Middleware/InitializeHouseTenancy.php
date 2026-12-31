<?php

namespace App\Http\Middleware;

use App\Models\House;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InitializeHouseTenancy
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'House context requires a first-party session.'], 403);
        }

        $user = $request->user();

        if ($user === null || $user->isSuperAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $houses = $user->teams()->where('is_active', true)->get();

        if ($houses->isEmpty()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $activeHouseId = $request->session()->get('active_house_id');
        $house = $houses->first(
            fn (House $house): bool => (string) $house->getKey() === (string) $activeHouseId,
        );

        if ($house === null && $activeHouseId !== null) {
            $request->session()->forget('active_house_id');
            $activeHouseId = null;
        }

        if ($house === null && $houses->count() === 1) {
            $house = $houses->first();
            $request->session()->put('active_house_id', $house->getKey());
        }

        if ($house === null) {
            return new JsonResponse(
                ['message' => 'Select an active House before accessing House data.'],
                $activeHouseId === null ? 409 : 403,
            );
        }

        $previousHouse = tenancy()->initialized ? tenant() : null;
        $previousTeamId = getPermissionsTeamId();
        $endedPreviousHouse = false;
        $initializedHouse = false;

        try {
            if ($previousHouse !== null && (string) $previousHouse->getTenantKey() !== (string) $house->getTenantKey()) {
                tenancy()->end();
                $endedPreviousHouse = true;
            }

            if ($previousHouse === null || $endedPreviousHouse) {
                tenancy()->initialize($house);
                $initializedHouse = true;
            }

            setPermissionsTeamId($house->getTenantKey());
            $user->unsetRelation('roles')->unsetRelation('permissions')->unsetRelation('teams');

            return $next($request);
        } finally {
            if ($initializedHouse && tenancy()->initialized) {
                tenancy()->end();
            }

            if ($endedPreviousHouse && $previousHouse !== null) {
                tenancy()->initialize($previousHouse);
            }

            setPermissionsTeamId($previousTeamId);
            $user->unsetRelation('roles')->unsetRelation('permissions')->unsetRelation('teams');
        }
    }
}
