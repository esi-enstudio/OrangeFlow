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
            ->with($this->relations())
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan): array => $this->publicPlanPayload($plan))
            ->values();

        return response()->json(['plans' => $plans]);
    }

    public function show(Plan $plan): JsonResponse
    {
        abort_unless(
            $plan->is_active && $plan->currentPrices()->exists(),
            404,
        );

        $plan->load($this->relations());

        return response()->json(['plan' => $this->publicPlanPayload($plan)]);
    }

    /**
     * @return array<string, \Closure>
     */
    private function relations(): array
    {
        return [
            'prices' => fn ($query) => $query
                ->where('is_current', true)
                ->orderBy('id'),
            'features' => fn ($query) => $query
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name'),
            'limits' => fn ($query) => $query->orderBy('key'),
        ];
    }
}
