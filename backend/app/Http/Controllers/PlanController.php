<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsPlanPayloads;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;

class PlanController extends Controller
{
    use FormatsPlanPayloads;

    public function index(): JsonResponse
    {
        $plans = Plan::query()
            ->purchasable()
            ->with(Plan::detailRelations(true))
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan): array => $this->publicPlanPayload($plan))
            ->values();

        return response()->json(['plans' => $plans]);
    }

    public function show(Plan $plan): JsonResponse
    {
        $plan = Plan::query()
            ->purchasable()
            ->whereKey($plan->getKey())
            ->with(Plan::detailRelations(true))
            ->firstOrFail();

        return response()->json(['plan' => $this->publicPlanPayload($plan)]);
    }
}
