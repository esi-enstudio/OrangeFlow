<?php

namespace App\Services;

use App\Contracts\PaymentGatewayDriver;
use App\Exceptions\GatewayException;
use App\Models\PaymentGateway;

class PaymentGatewayManager
{
    public function driver(PaymentGateway $gateway): PaymentGatewayDriver
    {
        return $this->driverFor((string) $gateway->driver);
    }

    public function driverFor(string $driver): PaymentGatewayDriver
    {
        $drivers = (array) config('billing.gateways.drivers', []);
        $class = $drivers[$driver] ?? null;

        if (! is_string($class) || ! class_exists($class)) {
            throw GatewayException::unsupportedDriver();
        }

        $instance = app($class);

        if (! $instance instanceof PaymentGatewayDriver) {
            throw GatewayException::unsupportedDriver();
        }

        return $instance;
    }

    public function supportsRecurring(PaymentGateway $gateway): bool
    {
        return $this->driver($gateway)->supportsRecurring();
    }

    /**
     * Driver catalog for admin configuration screens.
     *
     * @return array<int, array{driver: string, name: string, credential_keys: array<int, string>, supports_recurring: bool}>
     */
    public function supportedDrivers(): array
    {
        $drivers = (array) config('billing.gateways.drivers', []);
        $metadata = [];

        foreach (array_keys($drivers) as $key) {
            try {
                $driver = $this->driverFor((string) $key);
            } catch (GatewayException) {
                continue;
            }

            $metadata[] = [
                'driver' => (string) $key,
                'name' => $driver->name(),
                'credential_keys' => $driver->credentialKeys(),
                'supports_recurring' => $driver->supportsRecurring(),
            ];
        }

        return $metadata;
    }

    /**
     * @return array<int, string>
     */
    public function driverKeys(): array
    {
        return array_map(
            static fn (array $driver): string => $driver['driver'],
            $this->supportedDrivers(),
        );
    }
}
