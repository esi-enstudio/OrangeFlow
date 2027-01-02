<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Permission\Models\Role;
use Stancl\Tenancy\Database\Models\Tenant;

class House extends Tenant
{
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'house_user', 'house_id', 'user_id')
            ->wherePivot('model_type', User::class)
            ->distinct();
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class, 'house_id', 'id');
    }

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'name',
            'cluster',
            'region',
            'wh_region',
            'code',
            'district',
            'email',
            'address',
            'lifting_date',
            'latitude',
            'longitude',
            'bts_id',
            'logo_path',
            'banner_path',
            'is_active',
            'archived_at',
        ];
    }

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'lifting_date' => 'date:Y-m-d',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'archived_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }
}
