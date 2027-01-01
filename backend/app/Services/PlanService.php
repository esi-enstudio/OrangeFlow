<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\PlanPrice;
use App\Models\Scopes\HouseScope;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanService
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?User $actor = null): Plan
    {
        return DB::transaction(function () use ($data, $actor): Plan {
            $plan = Plan::create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'description' => $data['description'] ?? null,
                'display_order' => $data['display_order'] ?? 0,
                'is_popular' => $data['is_popular'] ?? false,
                'is_active' => $data['is_active'] ?? true,
            ]);

            if (array_key_exists('prices', $data)) {
                $this->syncPrices($plan, $data['prices']);
            }

            if (array_key_exists('feature_ids', $data)) {
                $plan->features()->sync($data['feature_ids']);
            }

            if (array_key_exists('limits', $data)) {
                $this->syncLimits($plan, $data['limits']);
            }

            $plan = $this->loadPlan($plan);
            $this->auditLog->record('plan.created', $plan, [], $this->snapshot($plan), $actor);

            return $plan;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Plan $plan, array $data, ?User $actor = null): Plan
    {
        return DB::transaction(function () use ($plan, $data, $actor): Plan {
            $oldSnapshot = $this->snapshot($this->loadPlan($plan));

            $plan->fill(array_intersect_key($data, array_flip([
                'name',
                'slug',
                'description',
                'display_order',
                'is_popular',
                'is_active',
            ])));

            if ($plan->isDirty()) {
                $plan->save();
            }

            if (array_key_exists('prices', $data)) {
                $this->syncPrices($plan, $data['prices']);
            }

            if (array_key_exists('feature_ids', $data)) {
                $plan->features()->sync($data['feature_ids']);
            }

            if (array_key_exists('limits', $data)) {
                $this->syncLimits($plan, $data['limits']);
            }

            $plan->refresh();
            $plan = $this->loadPlan($plan);
            $this->auditLog->record(
                'plan.updated',
                $plan,
                $oldSnapshot,
                $this->snapshot($plan),
                $actor,
            );

            return $plan;
        });
    }

    public function archive(Plan $plan, ?User $actor = null): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            if ($plan->is_active) {
                throw ValidationException::withMessages([
                    'is_active' => ['Deactivate the plan before archiving it.'],
                ]);
            }

            $hasActiveSubscriptions = Subscription::query()
                ->withoutGlobalScope(HouseScope::class)
                ->where('plan_id', $plan->getKey())
                ->whereIn('status', [
                    SubscriptionStatus::Active->value,
                    SubscriptionStatus::Trialing->value,
                ])
                ->exists();

            if ($hasActiveSubscriptions) {
                throw ValidationException::withMessages([
                    'plan' => ['This plan has active subscriptions and cannot be archived.'],
                ]);
            }

            $oldSnapshot = $this->snapshot($this->loadPlan($plan));
            $plan->delete();

            $this->auditLog->record('plan.archived', $plan, $oldSnapshot, [], $actor);
        });
    }

    private function loadPlan(Plan $plan): Plan
    {
        return $plan->load([
            'prices' => fn ($query) => $query
                ->where('is_current', true)
                ->orderBy('id'),
            'features' => fn ($query) => $query
                ->orderBy('sort_order')
                ->orderBy('name'),
            'limits' => fn ($query) => $query->orderBy('key'),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncPrices(Plan $plan, array $rows): void
    {
        /** @var Collection<int, PlanPrice> $current */
        $current = $plan->prices()
            ->where('is_current', true)
            ->get()
            ->keyBy(fn (PlanPrice $price): string => $price->billing_cycle->value);

        $incoming = [];

        foreach ($rows as $row) {
            $cycle = $row['billing_cycle'] instanceof BillingCycle
                ? $row['billing_cycle']->value
                : (string) $row['billing_cycle'];

            $incoming[$cycle] = [
                'price' => $this->normalizeMoney($row['price']),
                'discount' => $this->normalizeMoney($row['discount'] ?? '0'),
                'duration_days' => (int) $row['duration_days'],
            ];
        }

        foreach ($current as $cycle => $price) {
            if (! array_key_exists($cycle, $incoming)) {
                $price->is_current = false;
                $price->save();
            }
        }

        foreach ($incoming as $cycle => $values) {
            $existing = $current->get($cycle);

            if (
                $existing !== null
                && $existing->price === $values['price']
                && $existing->discount === $values['discount']
                && $existing->duration_days === $values['duration_days']
            ) {
                continue;
            }

            if ($existing !== null) {
                $existing->is_current = false;
                $existing->save();
            }

            $latestVersion = (int) $plan->prices()
                ->where('billing_cycle', $cycle)
                ->max('version');

            $plan->prices()->create([
                'billing_cycle' => $cycle,
                'price' => $values['price'],
                'discount' => $values['discount'],
                'duration_days' => $values['duration_days'],
                'version' => $latestVersion + 1,
                'is_current' => true,
            ]);
        }
    }

    /**
     * @param  array<string, int|string|null>  $limits
     */
    private function syncLimits(Plan $plan, array $limits): void
    {
        if ($limits === []) {
            $plan->limits()->delete();

            return;
        }

        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($limits));

        $plan->limits()->whereNotIn('key', $keys)->delete();

        foreach ($limits as $key => $value) {
            $plan->limits()->updateOrCreate(
                ['key' => (string) $key],
                ['value' => $value === null ? null : (int) $value],
            );
        }
    }

    private function normalizeMoney(mixed $value): string
    {
        if (is_float($value)) {
            $value = number_format($value, 2, '.', '');
        }

        $normalized = trim((string) $value);

        if (str_starts_with($normalized, '+')) {
            $normalized = substr($normalized, 1);
        }

        if (str_starts_with($normalized, '.')) {
            $normalized = '0'.$normalized;
        } elseif (str_starts_with($normalized, '-.')) {
            $normalized = '-0'.substr($normalized, 1);
        }

        return bcadd($normalized, '0', 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Plan $plan): array
    {
        return [
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'display_order' => $plan->display_order,
            'is_popular' => $plan->is_popular,
            'is_active' => $plan->is_active,
            'prices' => $plan->prices
                ->sortBy(fn (PlanPrice $price): int => array_search($price->billing_cycle, BillingCycle::cases(), true))
                ->map(fn (PlanPrice $price): array => [
                    'billing_cycle' => $price->billing_cycle->value,
                    'price' => $price->price,
                    'discount' => $price->discount,
                    'duration_days' => $price->duration_days,
                    'version' => $price->version,
                ])
                ->values()
                ->all(),
            'features' => $plan->features
                ->pluck('slug')
                ->sort()
                ->values()
                ->all(),
            'limits' => $plan->limits
                ->mapWithKeys(fn (PlanLimit $limit): array => [$limit->key => $limit->value])
                ->all(),
        ];
    }
}
