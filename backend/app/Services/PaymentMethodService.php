<?php

namespace App\Services;

use App\Enums\PaymentMethodType;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

class PaymentMethodService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly PaymentMethodLogoService $logos,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?UploadedFile $logo = null, ?User $actor = null): PaymentMethod
    {
        $logoPath = $logo !== null ? $this->logos->store($logo) : null;

        try {
            return DB::transaction(function () use ($data, $logoPath, $actor): PaymentMethod {
                $method = PaymentMethod::create([
                    'name' => $data['name'],
                    'payment_type' => $data['payment_type'],
                    'account_number' => $data['account_number'],
                    'account_type' => $data['account_type'],
                    'instructions' => $data['instructions'] ?? null,
                    'logo_path' => $logoPath,
                    'is_active' => $data['is_active'] ?? true,
                ]);

                $this->auditLog->record(
                    'payment_method.created',
                    $method,
                    [],
                    $this->snapshot($method),
                    $actor,
                );

                return $method->refresh();
            });
        } catch (Throwable $exception) {
            if ($logoPath !== null) {
                $this->logos->delete($logoPath);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PaymentMethod $method, array $data, ?User $actor = null): PaymentMethod
    {
        return DB::transaction(function () use ($method, $data, $actor): PaymentMethod {
            $oldSnapshot = $this->snapshot($method);
            $updates = array_intersect_key($data, array_flip([
                'name',
                'payment_type',
                'account_number',
                'account_type',
                'instructions',
                'is_active',
            ]));

            $method->fill($updates);

            if ($method->isDirty()) {
                $method->save();
            }

            $method->refresh();

            $this->auditLog->record(
                'payment_method.updated',
                $method,
                $oldSnapshot,
                $this->snapshot($method),
                $actor,
            );

            return $method;
        });
    }

    public function updateLogo(
        PaymentMethod $method,
        UploadedFile $logo,
        ?User $actor = null,
    ): PaymentMethod {
        $newPath = $this->logos->store($logo);
        $oldPath = $method->logo_path;

        try {
            $updated = DB::transaction(function () use ($method, $newPath, $actor): PaymentMethod {
                $oldSnapshot = $this->snapshot($method);
                $method->logo_path = $newPath;
                $method->save();
                $method->refresh();

                $this->auditLog->record(
                    'payment_method.updated',
                    $method,
                    $oldSnapshot,
                    $this->snapshot($method),
                    $actor,
                );

                return $method;
            });
        } catch (Throwable $exception) {
            $this->logos->delete($newPath);

            throw $exception;
        }

        if ($oldPath !== null && $oldPath !== $newPath) {
            $this->logos->delete($oldPath);
        }

        return $updated;
    }

    public function deleteLogo(PaymentMethod $method, ?User $actor = null): PaymentMethod
    {
        $oldPath = $method->logo_path;

        $updated = DB::transaction(function () use ($method, $actor): PaymentMethod {
            $oldSnapshot = $this->snapshot($method);
            $method->logo_path = null;
            $method->save();
            $method->refresh();

            $this->auditLog->record(
                'payment_method.updated',
                $method,
                $oldSnapshot,
                $this->snapshot($method),
                $actor,
            );

            return $method;
        });

        $this->logos->delete($oldPath);

        return $updated;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(PaymentMethod $method): array
    {
        $type = $method->payment_type instanceof PaymentMethodType
            ? $method->payment_type
            : PaymentMethodType::from((string) $method->payment_type);

        return [
            'name' => $method->name,
            'payment_type' => $type->value,
            'account_number' => $method->account_number,
            'account_type' => $method->account_type,
            'instructions' => $method->instructions,
            'logo_path' => $method->logo_path,
            'is_active' => $method->is_active,
        ];
    }
}
