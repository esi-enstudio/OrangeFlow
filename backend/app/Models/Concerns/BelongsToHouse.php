<?php

namespace App\Models\Concerns;

use App\Models\House;
use App\Models\Scopes\HouseScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToHouse
{
    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class, 'house_id', 'id');
    }

    protected static function bootBelongsToHouse(): void
    {
        static::addGlobalScope(new HouseScope);

        static::creating(static function (Model $model): void {
            $houseId = static::activeHouseIdOrFail(
                'An active House context is required to create this record.',
            );
            $recordHouseId = $model->getAttribute('house_id');

            if ($recordHouseId !== null && (string) $recordHouseId !== $houseId) {
                throw new AuthorizationException('Cannot create a record for another House.');
            }

            $model->setAttribute('house_id', $houseId);
        });

        static::updating(static function (Model $model): void {
            $houseId = static::activeHouseIdOrFail(
                'An active House context is required to update this record.',
            );
            $originalHouseId = (string) $model->getRawOriginal('house_id');

            if ($originalHouseId !== $houseId || $model->isDirty('house_id')) {
                throw new AuthorizationException('Cannot update a record outside its House.');
            }
        });

        static::deleting(static function (Model $model): void {
            $houseId = static::activeHouseIdOrFail(
                'An active House context is required to delete this record.',
            );

            if ((string) $model->getRawOriginal('house_id') !== $houseId) {
                throw new AuthorizationException('Cannot delete a record outside its House.');
            }
        });
    }

    protected static function activeHouseIdOrFail(string $message): string
    {
        if (! tenancy()->initialized) {
            throw new AuthorizationException($message);
        }

        $house = tenant();

        if (! $house instanceof House || ! $house->isActive()) {
            throw new AuthorizationException($message);
        }

        return (string) $house->getTenantKey();
    }
}
