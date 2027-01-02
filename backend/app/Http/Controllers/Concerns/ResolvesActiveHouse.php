<?php

namespace App\Http\Controllers\Concerns;

use App\Models\House;

trait ResolvesActiveHouse
{
    protected function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }
}
