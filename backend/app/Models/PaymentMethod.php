<?php

namespace App\Models;

use App\Enums\PaymentMethodType;
use Database\Factories\PaymentMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'name',
    'payment_type',
    'account_number',
    'account_type',
    'instructions',
    'logo_path',
    'is_active',
])]
class PaymentMethod extends Model
{
    /** @use HasFactory<PaymentMethodFactory> */
    use HasFactory;

    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_type' => PaymentMethodType::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<PaymentMethod>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function requiresSenderNumber(): bool
    {
        return $this->payment_type->requiresSenderNumber();
    }

    public function logoUrl(): ?string
    {
        if ($this->logo_path === null) {
            return null;
        }

        return Storage::disk($this->logoDisk())->url($this->logo_path);
    }

    public static function logoDisk(): string
    {
        return (string) config('filesystems.payment_logo_disk', 'public');
    }

    /**
     * @return HasMany<PaymentSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(PaymentSubmission::class);
    }
}
