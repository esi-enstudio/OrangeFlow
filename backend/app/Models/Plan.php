<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'slug', 'description', 'display_order', 'is_popular', 'is_active'])]
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'display_order' => 0,
        'is_popular' => false,
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'is_popular' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<PlanPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /**
     * @return HasMany<PlanPrice, $this>
     */
    public function currentPrices(): HasMany
    {
        return $this->prices()->where('is_current', true);
    }

    /**
     * @return BelongsToMany<Feature, $this>
     */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class);
    }

    /**
     * @return HasMany<PlanLimit, $this>
     */
    public function limits(): HasMany
    {
        return $this->hasMany(PlanLimit::class);
    }

    /**
     * Plans that may be purchased: active, not archived, and currently priced.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopePurchasable(Builder $query): void
    {
        $query
            ->where('is_active', true)
            ->whereHas('prices', fn (Builder $prices): Builder => $prices->where('is_current', true));
    }

    /**
     * Eager-loading relations shared by admin, public, checkout, and plan-change payloads.
     *
     * @return array<string, \Closure>
     */
    public static function detailRelations(bool $onlyActiveFeatures = false): array
    {
        return [
            'prices' => fn ($query) => $query
                ->where('is_current', true)
                ->orderBy('id'),
            'features' => fn ($query) => $query
                ->when(
                    $onlyActiveFeatures,
                    fn ($features) => $features->where('is_active', true),
                )
                ->orderBy('sort_order')
                ->orderBy('name'),
            'limits' => fn ($query) => $query->orderBy('key'),
        ];
    }
}
