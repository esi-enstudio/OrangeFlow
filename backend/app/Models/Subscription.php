<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

#[Fillable([
    'house_id',
    'subscription_order_id',
    'plan_id',
    'plan_price_id',
    'status',
    'billing_cycle',
    'duration_days',
    'currency',
    'start_date',
    'end_date',
    'activated_at',
    'cancelled_at',
    'plan_snapshot',
    'price_snapshot',
])]
class Subscription extends Model
{
    use BelongsToHouse;

    /**
     * Internal flag that lets the controlled renewal flow update the subscription
     * period and reactivate an expired subscription while normal writes stay blocked.
     */
    private bool $renewalMutation = false;

    private bool $planChangeMutation = false;

    private bool $graceMutation = false;

    /**
     * Identity, plan, date, and snapshot fields that can never change after creation.
     */
    private const array IMMUTABLE_FIELDS = [
        'house_id',
        'subscription_order_id',
        'plan_id',
        'plan_price_id',
        'billing_cycle',
        'duration_days',
        'currency',
        'start_date',
        'end_date',
        'activated_at',
        'plan_snapshot',
        'price_snapshot',
        'grace_ends_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'currency' => 'BDT',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'duration_days' => 'integer',
            'start_date' => 'date',
            'end_date' => 'date',
            'activated_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'plan_snapshot' => 'array',
            'price_snapshot' => 'array',
            'grace_ends_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $subscription): void {
            if ($subscription->status === null) {
                $subscription->status = SubscriptionStatus::Pending;
            }
        });

        static::updating(function (self $subscription): void {
            if ($subscription->graceMutation) {
                $disallowed = array_values(array_diff(self::IMMUTABLE_FIELDS, ['grace_ends_at']));

                if ($subscription->isDirty($disallowed) || $subscription->isDirty('status')) {
                    throw new LogicException(
                        'Grace period updates cannot change subscription plan, dates, status, or snapshots.',
                    );
                }

                return;
            }

            $originalStatus = $subscription->getRawOriginal('status');
            $currentStatus = $originalStatus instanceof SubscriptionStatus
                ? $originalStatus
                : ($originalStatus !== null ? SubscriptionStatus::from((string) $originalStatus) : null);

            if (! $subscription->renewalMutation && ! $subscription->planChangeMutation) {
                if ($currentStatus !== null && $currentStatus->isTerminal()) {
                    throw new LogicException(
                        "Subscriptions with status {$currentStatus->value} cannot be modified.",
                    );
                }

                if ($subscription->isDirty(self::IMMUTABLE_FIELDS)) {
                    throw new LogicException(
                        'Subscription plan, dates, and price snapshots are immutable.',
                    );
                }

                if ($subscription->isDirty('status') && $currentStatus !== null) {
                    $target = $subscription->status instanceof SubscriptionStatus
                        ? $subscription->status
                        : SubscriptionStatus::from((string) $subscription->status);

                    if (! $currentStatus->canTransitionTo($target)) {
                        throw new LogicException(
                            "Subscription status cannot transition from {$currentStatus->value} to {$target->value}.",
                        );
                    }
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Subscriptions cannot be deleted.');
        });
    }

    public function statusEnum(): SubscriptionStatus
    {
        return $this->status instanceof SubscriptionStatus
            ? $this->status
            : SubscriptionStatus::from((string) $this->status);
    }

    /**
     * Controlled renewal update: extends an active subscription from the day
     * after its current end date, or restarts an expired subscription from the
     * supplied new start date.
     */
    /**
     * Calculate a renewal period using the shared extension/restart rule:
     * access-granting subscriptions extend from the day after end_date;
     * expired or overdue subscriptions restart from the calculation day.
     *
     * @return array{mode: 'extension'|'restart', start: Carbon, end: Carbon}
     */
    public function renewalPeriod(int $durationDays, ?Carbon $today = null): array
    {
        $durationDays = max(1, $durationDays);
        $day = ($today ?? now())->copy()->startOfDay();
        $status = $this->statusEnum();
        $endDate = $this->end_date?->copy()->startOfDay();
        $isActiveWindow = $status->grantsAccess()
            && $endDate !== null
            && $day->lessThanOrEqualTo($endDate);

        if ($isActiveWindow) {
            $mode = 'extension';
            $start = $endDate->copy()->addDay()->startOfDay();
        } else {
            $mode = 'restart';
            $start = $day->copy();
        }

        return [
            'mode' => $mode,
            'start' => $start,
            'end' => $start->copy()->addDays($durationDays - 1),
        ];
    }

    public function applyRenewalPeriod(
        ?string $startDate,
        string $endDate,
        ?\DateTimeInterface $activatedAt = null,
    ): bool {
        $current = $this->statusEnum();

        if (! in_array($current, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
            SubscriptionStatus::Expired,
        ], true)) {
            throw new LogicException(
                "Subscriptions with status {$current->value} cannot be renewed.",
            );
        }

        $effectiveStart = $startDate ?? $this->start_date?->format('Y-m-d');

        if ($effectiveStart === null || Carbon::parse($endDate)->lt(Carbon::parse($effectiveStart))) {
            throw new LogicException('A renewal period must end on or after its start date.');
        }

        $this->renewalMutation = true;

        try {
            if ($startDate !== null) {
                $this->start_date = $startDate;
            }

            $this->end_date = $endDate;
            $this->status = SubscriptionStatus::Active;
            $this->cancelled_at = null;
            $this->grace_ends_at = null;

            if ($activatedAt !== null) {
                $this->activated_at = $activatedAt;
            }

            return $this->save();
        } finally {
            $this->renewalMutation = false;
        }
    }

    public function applyPlanChange(
        int $planId,
        int $planPriceId,
        string $billingCycle,
        int $durationDays,
        array $planSnapshot,
        array $priceSnapshot,
        ?string $startDate = null,
        bool $allowExpired = false,
    ): bool {
        $current = $this->statusEnum();
        $allowed = [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
        ];

        if ($allowExpired) {
            $allowed[] = SubscriptionStatus::Expired;
        }

        if (! in_array($current, $allowed, true)) {
            throw new LogicException(
                "Subscriptions with status {$current->value} cannot be changed.",
            );
        }

        $duration = max(1, $durationDays);
        $effectiveStart = $startDate !== null
            ? Carbon::parse($startDate)->startOfDay()
            : now()->startOfDay();
        $endDate = $effectiveStart->copy()->addDays($duration - 1);

        $this->planChangeMutation = true;

        try {
            $this->plan_id = $planId;
            $this->plan_price_id = $planPriceId;
            $this->billing_cycle = $billingCycle;
            $this->duration_days = $duration;
            if ($startDate !== null) {
                $this->start_date = $effectiveStart;
            }
            $this->end_date = $endDate;
            $this->grace_ends_at = null;
            $this->activated_at = now();
            $this->cancelled_at = null;
            $this->status = SubscriptionStatus::Active;
            $this->plan_snapshot = $planSnapshot;
            $this->price_snapshot = $priceSnapshot;

            return $this->save();
        } finally {
            $this->planChangeMutation = false;
        }
    }

    /**
     * Controlled failure-grace update: extends access (not the paid period)
     * while an automatic payment retry is pending.
     */
    public function applyGracePeriod(string $until): bool
    {
        $current = $this->statusEnum();

        if (! in_array($current, [
            SubscriptionStatus::Active,
            SubscriptionStatus::Trialing,
        ], true)) {
            throw new LogicException(
                "Subscriptions with status {$current->value} cannot receive a grace period.",
            );
        }

        if ($this->end_date !== null && Carbon::parse($until)->lt($this->end_date->copy()->startOfDay())) {
            throw new LogicException('A grace period cannot end before the subscription end date.');
        }

        $this->graceMutation = true;

        try {
            $this->grace_ends_at = Carbon::parse($until)->startOfDay();

            return $this->save();
        } finally {
            $this->graceMutation = false;
        }
    }

    public function hasAccess(): bool
    {
        if (! $this->statusEnum()->grantsAccess()) {
            return false;
        }

        $today = now()->startOfDay();
        $endDate = $this->end_date?->copy()->startOfDay();
        $graceEnd = $this->grace_ends_at?->copy()->startOfDay();

        if ($endDate !== null && $today->lessThanOrEqualTo($endDate)) {
            return true;
        }

        return $graceEnd !== null && $today->lessThanOrEqualTo($graceEnd);
    }

    public function remainingDays(): int
    {
        $endDate = $this->end_date?->copy()->startOfDay();
        $graceEnd = $this->grace_ends_at?->copy()->startOfDay();

        if ($graceEnd !== null && ($endDate === null || $graceEnd->greaterThan($endDate))) {
            $endDate = $graceEnd;
        }

        if ($endDate === null) {
            return 0;
        }

        $days = (int) now()->startOfDay()->diffInDays($endDate, false) + 1;

        return max(0, $days);
    }

    /**
     * Features frozen in the plan snapshot at activation time.
     *
     * @return array<int, array{id: mixed, name: mixed, slug: mixed, description: mixed}>
     */
    public function features(): array
    {
        $features = $this->plan_snapshot['features'] ?? [];

        if (! is_array($features)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $feature): array => [
                'id' => is_array($feature) ? ($feature['id'] ?? null) : null,
                'name' => is_array($feature) ? ($feature['name'] ?? null) : null,
                'slug' => is_array($feature) ? ($feature['slug'] ?? null) : null,
                'description' => is_array($feature) ? ($feature['description'] ?? null) : null,
            ],
            $features,
        ));
    }

    /**
     * @return array<int, array{id: mixed, name: mixed, slug: mixed, description: mixed}>
     */
    public function availableFeatures(): array
    {
        return $this->hasAccess() ? $this->features() : [];
    }

    /**
     * @return array<string, int|null>
     */
    public function limits(): array
    {
        $limits = $this->plan_snapshot['limits'] ?? [];

        if (! is_array($limits)) {
            return [];
        }

        $normalized = [];

        foreach ($limits as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $normalized[$key] = $value === null ? null : (int) $value;
        }

        return $normalized;
    }

    public function hasFeature(string $slug): bool
    {
        $needle = strtolower(trim($slug));

        foreach ($this->features() as $feature) {
            if (is_string($feature['slug']) && strtolower($feature['slug']) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public function featureSlugs(): array
    {
        $slugs = [];

        foreach ($this->features() as $feature) {
            if (is_string($feature['slug']) && $feature['slug'] !== '') {
                $slugs[] = $feature['slug'];
            }
        }

        return $slugs;
    }

    /**
     * @return HasMany<SubscriptionRenewal, $this>
     */
    public function renewals(): HasMany
    {
        return $this->hasMany(SubscriptionRenewal::class);
    }

    /**
     * @return BelongsTo<SubscriptionOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<PlanPrice, $this>
     */
    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class);
    }
}
