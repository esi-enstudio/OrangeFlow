<?php

namespace App\Support;

use App\Models\Feature;
use App\Models\Plan;
use App\Models\PlanLimit;

final class PlanSnapshot
{
    /**
     * @return array<string, mixed>
     */
    public static function fromPlan(Plan $plan): array
    {
        $limits = $plan->limits
            ->mapWithKeys(fn (PlanLimit $limit): array => [$limit->key => $limit->value])
            ->all();

        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'features' => $plan->features
                ->map(fn (Feature $feature): array => [
                    'id' => $feature->getKey(),
                    'name' => $feature->name,
                    'slug' => $feature->slug,
                ])
                ->values()
                ->all(),
            'limits' => $limits === [] ? (object) [] : $limits,
        ];
    }
}
