<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsPlanPayloads;
use App\Http\Requests\StorePlanRequest;
use App\Http\Requests\UpdatePlanRequest;
use App\Models\Plan;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class AdminPlanController extends Controller
{
    use FormatsPlanPayloads;

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Plan::class);

        $plans = Plan::query()
            ->with($this->relations())
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Plan $plan): array => $this->adminPlanPayload($plan))
            ->values();

        return response()->json(['plans' => $plans]);
    }

    public function store(StorePlanRequest $request, PlanService $planService): JsonResponse
    {
        $plan = $planService->create($request->validated(), $request->user());

        return response()->json(['plan' => $this->adminPlanPayload($plan)], 201);
    }

    public function show(Plan $plan): JsonResponse
    {
        Gate::authorize('view', $plan);

        $plan->load($this->relations());

        return response()->json(['plan' => $this->adminPlanPayload($plan)]);
    }

    public function update(
        UpdatePlanRequest $request,
        Plan $plan,
        PlanService $planService,
    ): JsonResponse {
        $plan = $planService->update($plan, $request->validated(), $request->user());

        return response()->json(['plan' => $this->adminPlanPayload($plan)]);
    }

    public function destroy(Request $request, Plan $plan, PlanService $planService): Response
    {
        Gate::authorize('delete', $plan);

        $planService->archive($plan, $request->user());

        return response()->noContent();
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
                ->orderBy('sort_order')
                ->orderBy('name'),
            'limits' => fn ($query) => $query->orderBy('key'),
        ];
    }
}
