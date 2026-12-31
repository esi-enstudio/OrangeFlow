<?php

namespace App\Models\Scopes;

use App\Models\House;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class HouseScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! tenancy()->initialized) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $house = tenant();

        if (! $house instanceof House || ! $house->isActive()) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('house_id'), $house->getTenantKey());
    }
}
