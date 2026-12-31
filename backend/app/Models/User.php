<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Scopes\UserHouseScope;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'avatar_path', 'otp_failed_attempts', 'otp_blocked_at'])]
#[ScopedBy([UserHouseScope::class])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $attributes = [
        'login_otp_enabled' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'login_otp_enabled' => 'boolean',
            'otp_failed_attempts' => 'integer',
            'otp_blocked_at' => 'datetime',
        ];
    }

    public function isOtpBlocked(): bool
    {
        return ! $this->isSuperAdmin() && $this->otp_blocked_at !== null;
    }

    public function isSuperAdmin(): bool
    {
        return $this->legacy_role === 'super_admin';
    }

    /**
     * @return list<string>
     */
    public function rolesForActiveHouse(): array
    {
        if ($this->isSuperAdmin() || ! request()->hasSession()) {
            return [];
        }

        $houses = $this->teams()->where('is_active', true);
        $activeHouseId = request()->session()->get('active_house_id');

        if ($activeHouseId === null) {
            $memberships = $houses->limit(2)->get();
            $house = $memberships->count() === 1 ? $memberships->first() : null;
        } else {
            $house = $houses->whereKey($activeHouseId)->first();
        }

        if ($house === null) {
            return [];
        }

        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($house->getTenantKey());
            $this->unsetRelation('roles')->unsetRelation('permissions');

            return $this->getRoleNames()->values()->all();
        } finally {
            setPermissionsTeamId($previousTeamId);
            $this->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    public function avatarUrl(): ?string
    {
        if ($this->avatar_path === null) {
            return null;
        }

        return Storage::disk((string) config('filesystems.avatar_disk', 'public'))->url($this->avatar_path);
    }

    /**
     * @return array<string, mixed>
     */
    public function toAuthPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->legacy_role,
            'roles' => $this->rolesForActiveHouse(),
            'avatar_url' => $this->avatarUrl(),
            'login_otp_enabled' => $this->login_otp_enabled,
        ];
    }
}
