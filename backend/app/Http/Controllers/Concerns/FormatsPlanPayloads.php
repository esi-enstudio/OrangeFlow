<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\BillingCycle;
use App\Models\Feature;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use Illuminate\Support\Collection;

trait FormatsPlanPayloads
{
    /**
     * @return array<string, mixed>
     */
    protected function adminPlanPayload(Plan $plan): array
    {
        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'display_order' => $plan->display_order,
            'is_popular' => $plan->is_popular,
            'is_active' => $plan->is_active,
            'prices' => $this->currentPlanPrices($plan)
                ->map(fn (PlanPrice $price): array => $this->planPricePayload($price, true))
                ->values()
                ->all(),
            'features' => $plan->features
                ->map(fn (Feature $feature): array => $this->adminFeaturePayload($feature))
                ->values()
                ->all(),
            'limits' => $this->planLimitsPayload($plan),
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function publicPlanPayload(Plan $plan): array
    {
        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'display_order' => $plan->display_order,
            'is_popular' => $plan->is_popular,
            'prices' => $this->currentPlanPrices($plan)
                ->map(fn (PlanPrice $price): array => $this->planPricePayload($price, false))
                ->values()
                ->all(),
            'features' => $plan->features
                ->where('is_active', true)
                ->map(fn (Feature $feature): array => [
                    'id' => $feature->getKey(),
                    'name' => $feature->name,
                    'slug' => $feature->slug,
                    'description' => $feature->description,
                ])
                ->values()
                ->all(),
            'limits' => $this->planLimitsPayload($plan),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function adminFeaturePayload(Feature $feature): array
    {
        return [
            'id' => $feature->getKey(),
            'name' => $feature->name,
            'slug' => $feature->slug,
            'description' => $feature->description,
            'sort_order' => $feature->sort_order,
            'is_active' => $feature->is_active,
        ];
    }

    /**
     * @return Collection<int, PlanPrice>
     */
    private function currentPlanPrices(Plan $plan)
    {
        $order = [
            BillingCycle::Monthly->value => 0,
            BillingCycle::Quarterly->value => 1,
            BillingCycle::Yearly->value => 2,
        ];

        return $plan->prices
            ->where('is_current', true)
            ->sortBy(fn (PlanPrice $price): int => $order[$price->billing_cycle->value] ?? 99)
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function planPricePayload(PlanPrice $price, bool $includeVersion): array
    {
        $payload = [
            'id' => $price->getKey(),
            'billing_cycle' => $price->billing_cycle->value,
            'price' => $price->price,
            'discount' => $price->discount,
            'final_price' => $price->finalPrice(),
            'duration_days' => $price->duration_days,
        ];

        if ($includeVersion) {
            $payload['version'] = $price->version;
        }

        return $payload;
    }

    /**
     * @return array<string, int|null>|object
     */
    private function planLimitsPayload(Plan $plan): array|object
    {
        $limits = $plan->limits
            ->sortBy('key')
            ->mapWithKeys(fn (PlanLimit $limit): array => [$limit->key => $limit->value])
            ->all();

        return $limits === [] ? (object) [] : $limits;
    }
}
