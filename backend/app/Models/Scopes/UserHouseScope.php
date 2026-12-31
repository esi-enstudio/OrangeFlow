<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class UserHouseScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (tenancy()->initialized) {
            $houseId = tenant()->getTenantKey();

            $builder->whereHas('teams', static function (Builder $query) use ($houseId): void {
                $query->whereKey($houseId);
            });
        }
    }
}
