<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsPlanPayloads;
use App\Http\Requests\StoreFeatureRequest;
use App\Models\Feature;
use App\Services\FeatureService;
use Illuminate\Http\JsonResponse;

class AdminFeatureController extends Controller
{
    use FormatsPlanPayloads;

    public function index(): JsonResponse
    {
        $features = Feature::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Feature $feature): array => $this->adminFeaturePayload($feature))
            ->values();

        return response()->json(['features' => $features]);
    }

    public function store(StoreFeatureRequest $request, FeatureService $featureService): JsonResponse
    {
        $feature = $featureService->create($request->validated(), $request->user());

        return response()->json(['feature' => $this->adminFeaturePayload($feature)], 201);
    }
}
