<?php

namespace App\Models;

use App\Enums\GatewayMode;
use App\Services\PaymentGatewayManager;
use Database\Factories\PaymentGatewayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'name',
    'slug',
    'driver',
    'merchant_id',
    'credentials',
    'mode',
    'is_active',
    'sort_order',
    'created_by',
    'updated_by',
])]
class PaymentGateway extends Model
{
    /** @use HasFactory<PaymentGatewayFactory> */
    use HasFactory;

    /**
     * Encrypted credentials must never be serialized or logged.
     */
    protected $hidden = [
        'credentials',
    ];

    protected $attributes = [
        'mode' => 'sandbox',
        'is_active' => false,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'mode' => GatewayMode::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function modeEnum(): GatewayMode
    {
        return $this->mode instanceof GatewayMode
            ? $this->mode
            : GatewayMode::from((string) $this->mode);
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialsArray(): array
    {
        $credentials = $this->credentials;

        return is_array($credentials) ? $credentials : [];
    }

    public function credential(string $key): ?string
    {
        $value = $this->credentialsArray()[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function hasRequiredCredentials(): bool
    {
        foreach (app(PaymentGatewayManager::class)->driver($this)->credentialKeys() as $key) {
            if ($this->credential($key) === null) {
                return false;
            }
        }

        return true;
    }
}
