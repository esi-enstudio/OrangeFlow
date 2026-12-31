<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHouseRequest;
use App\Http\Requests\UpdateHouseRequest;
use App\Models\House;
use Illuminate\Http\JsonResponse;

class AdminHouseController extends Controller
{
    public function index(): JsonResponse
    {
        $houses = House::query()
            ->orderBy('name')
            ->get()
            ->map(fn (House $house): array => $this->housePayload($house))
            ->values();

        return response()->json(['houses' => $houses]);
    }

    public function store(StoreHouseRequest $request): JsonResponse
    {
        $house = House::create($request->validated());

        return response()->json(['house' => $this->housePayload($house)], 201);
    }

    public function show(House $house): JsonResponse
    {
        return response()->json(['house' => $this->housePayload($house)]);
    }

    public function update(UpdateHouseRequest $request, House $house): JsonResponse
    {
        $house->fill($request->validated());
        $house->save();

        return response()->json(['house' => $this->housePayload($house)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function housePayload(House $house): array
    {
        return [
            'id' => (string) $house->getKey(),
            'cluster' => $house->cluster,
            'region' => $house->region,
            'wh_region' => $house->wh_region,
            'code' => $house->code,
            'name' => $house->name,
            'district' => $house->district,
            'email' => $house->email,
            'address' => $house->address,
            'lifting_date' => $house->lifting_date?->toDateString(),
            'latitude' => $house->latitude,
            'longitude' => $house->longitude,
            'bts_id' => $house->bts_id,
            'is_active' => $house->is_active,
            'created_at' => $house->created_at?->toIso8601String(),
            'updated_at' => $house->updated_at?->toIso8601String(),
        ];
    }
}
