<?php

namespace Tests\Fixtures;

use App\Models\HouseOwnedModel;

class HouseScopedRecord extends HouseOwnedModel
{
    protected $table = 'house_scoped_records';

    protected $fillable = ['name'];
}
