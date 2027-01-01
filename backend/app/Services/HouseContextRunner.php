<?php

namespace App\Services;

use App\Models\House;
use Closure;

class HouseContextRunner
{
    /**
     * Run a callback inside the given House tenancy context and restore the
     * previous context afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(House $house, Closure $callback): mixed
    {
        $previousHouse = tenancy()->initialized ? tenant() : null;
        $previousTeamId = getPermissionsTeamId();

        if (
            $previousHouse instanceof House
            && (string) $previousHouse->getTenantKey() === (string) $house->getKey()
        ) {
            setPermissionsTeamId($house->getKey());

            try {
                return $callback();
            } finally {
                setPermissionsTeamId($previousTeamId);
            }
        }

        if ($previousHouse !== null) {
            tenancy()->end();
        }

        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());

        try {
            return $callback();
        } finally {
            setPermissionsTeamId($previousTeamId);
            tenancy()->end();

            if ($previousHouse instanceof House) {
                tenancy()->initialize($previousHouse);
            }
        }
    }
}
