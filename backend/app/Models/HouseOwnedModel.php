<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Model;

abstract class HouseOwnedModel extends Model
{
    use BelongsToHouse;
}
