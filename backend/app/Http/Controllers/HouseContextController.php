<?php

namespace App\Http\Controllers;

use App\Http\Requests\SelectHouseContextRequest;
use App\Models\House;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HouseContextController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'House context requires a first-party session.'], 403);
        }

        $user = $request->user();

        if ($user->isSuperAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $houses = $user->teams()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($houses->isEmpty()) {
            $request->session()->forget('active_house_id');

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $activeHouseId = $request->session()->get('active_house_id');
        $activeHouse = $houses->first(
            fn (House $house): bool => (string) $house->getKey() === (string) $activeHouseId,
        );

        if ($activeHouse === null) {
            $request->session()->forget('active_house_id');

            if ($houses->count() === 1) {
                $activeHouse = $houses->first();
                $request->session()->put('active_house_id', $activeHouse->getKey());
            }
        }

        return response()->json([
            'house' => $activeHouse === null ? null : $this->housePayload($activeHouse),
            'houses' => $houses->map(fn (House $house): array => $this->housePayload($house))->values(),
        ]);
    }

    public function update(SelectHouseContextRequest $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'House context requires a first-party session.'], 403);
        }

        $user = $request->user();

        if ($user->isSuperAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $house = $user->teams()
            ->whereKey($request->string('house_id')->toString())
            ->where('is_active', true)
            ->first();

        if ($house === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $request->session()->put('active_house_id', $house->getKey());

        return response()->json([
            'house' => $this->housePayload($house),
        ]);
    }

    /**
     * @return array{id: string, name: string}
     */
    private function housePayload(House $house): array
    {
        return [
            'id' => (string) $house->getKey(),
            'name' => $house->name,
        ];
    }
}
