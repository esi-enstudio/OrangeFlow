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

    public function resolvedType(): PaymentMethodType
    {
        return $this->payment_type instanceof PaymentMethodType
            ? $this->payment_type
            : PaymentMethodType::from((string) $this->payment_type);
    }

    public function requiresSenderNumber(): bool
    {
        return $this->resolvedType()->requiresSenderNumber();
    }

    /**
     * Immutable snapshot stored on payment submissions at submit time.
     *
     * @return array<string, mixed>
     */
    public function submissionSnapshot(): array
    {
        $type = $this->resolvedType();

        return [
            'id' => $this->getKey(),
            'name' => $this->name,
            'payment_type' => $type->value,
            'payment_type_label' => $type->label(),
            'account_number' => $this->account_number,
            'account_type' => $this->account_type,
            'instructions' => $this->instructions,
            'logo_url' => $this->logoUrl(),
            'requires_sender_number' => $type->requiresSenderNumber(),
        ];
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
