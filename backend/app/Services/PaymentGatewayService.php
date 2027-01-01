<?php

namespace App\Services;

use App\Enums\GatewayMode;
use App\Exceptions\GatewayException;
use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentGatewayService
{
    public function __construct(
        private readonly PaymentGatewayManager $manager,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listPayloads(): array
    {
        return PaymentGateway::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentGateway $gateway): array => $this->payload($gateway))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(PaymentGateway $gateway): array
    {
        $driver = null;
        $supportsRecurring = false;

        try {
            $driver = $this->manager->driver($gateway);
            $supportsRecurring = $driver->supportsRecurring();
        } catch (GatewayException) {
            // Keep payload readable for legacy/unknown drivers.
        }

        return [
            'id' => $gateway->getKey(),
            'name' => $gateway->name,
            'slug' => $gateway->slug,
            'driver' => $gateway->driver,
            'driver_name' => $driver?->name(),
            'merchant_id' => $gateway->merchant_id,
            'mode' => $gateway->modeEnum()->value,
            'mode_label' => $gateway->modeEnum()->label(),
            'is_active' => (bool) $gateway->is_active,
            'sort_order' => (int) $gateway->sort_order,
            'supports_recurring' => $supportsRecurring,
            'credentials_configured' => $this->credentialsConfigured($gateway),
            'created_at' => $gateway->created_at?->toIso8601String(),
            'updated_at' => $gateway->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function credentialsConfigured(PaymentGateway $gateway): array
    {
        try {
            $keys = $this->manager->driver($gateway)->credentialKeys();
        } catch (GatewayException) {
            return [];
        }

        $configured = [];

        foreach ($keys as $key) {
            $configured[$key] = $gateway->credential($key) !== null;
        }

        return $configured;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): PaymentGateway
    {
        $driver = (string) $data['driver'];
        $driverInstance = $this->manager->driverFor($driver);
        $credentials = $this->filterCredentials($data['credentials'] ?? [], $driverInstance->credentialKeys());
        $mode = GatewayMode::from((string) ($data['mode'] ?? 'sandbox'));
        $isActive = (bool) ($data['is_active'] ?? false);

        if ($isActive && ! $this->hasAllCredentials($credentials, $driverInstance->credentialKeys())) {
            throw ValidationException::withMessages([
                'credentials' => ['All required credentials must be provided before activating the gateway.'],
            ]);
        }

        return DB::transaction(function () use ($data, $actor, $driver, $credentials, $mode, $isActive): PaymentGateway {
            $gateway = PaymentGateway::create([
                'name' => trim((string) $data['name']),
                'slug' => $this->uniqueSlug((string) $data['name']),
                'driver' => $driver,
                'merchant_id' => $this->nullableString($data['merchant_id'] ?? null),
                'credentials' => $credentials,
                'mode' => $mode,
                'is_active' => $isActive,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            $this->auditLog->record(
                'payment_gateway.created',
                $gateway,
                [],
                [
                    'name' => $gateway->name,
                    'slug' => $gateway->slug,
                    'driver' => $gateway->driver,
                    'merchant_id' => $gateway->merchant_id,
                    'mode' => $gateway->modeEnum()->value,
                    'is_active' => (bool) $gateway->is_active,
                    'credentials_configured' => $this->credentialsConfigured($gateway),
                ],
                $actor,
            );

            return $gateway->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PaymentGateway $gateway, array $data, User $actor): PaymentGateway
    {
        $driver = isset($data['driver']) ? (string) $data['driver'] : (string) $gateway->driver;
        $driverInstance = $this->manager->driverFor($driver);
        $driverChanged = $driver !== (string) $gateway->driver;

        $credentials = $driverChanged
            ? $this->filterCredentials($data['credentials'] ?? [], $driverInstance->credentialKeys())
            : array_merge(
                $gateway->credentialsArray(),
                $this->filterCredentials($data['credentials'] ?? [], $driverInstance->credentialKeys()),
            );

        $mode = isset($data['mode'])
            ? GatewayMode::from((string) $data['mode'])
            : $gateway->modeEnum();
        $isActive = array_key_exists('is_active', $data)
            ? (bool) $data['is_active']
            : (bool) $gateway->is_active;

        if ($isActive && ! $this->hasAllCredentials($credentials, $driverInstance->credentialKeys())) {
            throw ValidationException::withMessages([
                'credentials' => ['All required credentials must be provided before activating the gateway.'],
            ]);
        }

        return DB::transaction(function () use ($gateway, $data, $actor, $driver, $driverChanged, $credentials, $mode, $isActive): PaymentGateway {
            $oldValues = [
                'name' => $gateway->name,
                'slug' => $gateway->slug,
                'driver' => $gateway->driver,
                'merchant_id' => $gateway->merchant_id,
                'mode' => $gateway->modeEnum()->value,
                'is_active' => (bool) $gateway->is_active,
            ];

            if (isset($data['name']) && trim((string) $data['name']) !== '') {
                $gateway->name = trim((string) $data['name']);
            }

            if (array_key_exists('merchant_id', $data)) {
                $gateway->merchant_id = $this->nullableString($data['merchant_id']);
            }

            if (array_key_exists('sort_order', $data)) {
                $gateway->sort_order = (int) $data['sort_order'];
            }

            $gateway->driver = $driver;
            $gateway->credentials = $credentials;
            $gateway->mode = $mode;
            $gateway->is_active = $isActive;
            $gateway->updated_by = $actor->getKey();
            $gateway->save();

            $this->auditLog->record(
                'payment_gateway.updated',
                $gateway,
                $oldValues,
                [
                    'name' => $gateway->name,
                    'slug' => $gateway->slug,
                    'driver' => $gateway->driver,
                    'merchant_id' => $gateway->merchant_id,
                    'mode' => $gateway->modeEnum()->value,
                    'is_active' => (bool) $gateway->is_active,
                    'driver_changed' => $driverChanged,
                    'credentials_configured' => $this->credentialsConfigured($gateway),
                ],
                $actor,
            );

            return $gateway->refresh();
        });
    }

    /**
     * Fill missing credential keys from the incoming payload and drop unknown keys.
     *
     * @param  mixed  $input
     * @param  array<int, string>  $keys
     * @return array<string, string>
     */
    private function filterCredentials(mixed $input, array $keys): array
    {
        if (! is_array($input)) {
            return [];
        }

        $filtered = [];

        foreach ($keys as $key) {
            $value = $input[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $filtered[$key] = trim($value);
            }
        }

        return $filtered;
    }

    /**
     * @param  array<string, string>  $credentials
     * @param  array<int, string>  $keys
     */
    private function hasAllCredentials(array $credentials, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! isset($credentials[$key]) || trim((string) $credentials[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? Str::limit($base, 40, '') : 'gateway';
        $slug = $base;
        $attempt = 1;

        while (PaymentGateway::query()->where('slug', $slug)->exists()) {
            $attempt++;
            $slug = Str::limit($base, 40, '').'-'.$attempt;
        }

        return $slug;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
