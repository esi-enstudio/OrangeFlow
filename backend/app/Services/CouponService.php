<?php

namespace App\Services;

use App\Enums\CouponDiscountType;
use App\Models\Coupon;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CouponService
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?User $actor = null): Coupon
    {
        return DB::transaction(function () use ($data, $actor): Coupon {
            $coupon = Coupon::create([
                'code' => $this->normalizeCode((string) $data['code']),
                'description' => $data['description'] ?? null,
                'discount_type' => $data['discount_type'],
                'discount_value' => $data['discount_value'],
                'max_discount_amount' => $data['max_discount_amount'] ?? null,
                'min_purchase_amount' => $data['min_purchase_amount'] ?? '0',
                'valid_from' => $this->normalizeDate($data['valid_from'] ?? null),
                'valid_until' => $this->normalizeDate($data['valid_until'] ?? null),
                'is_active' => $data['is_active'] ?? true,
            ]);

            $this->auditLog->record(
                'coupon.created',
                $coupon,
                [],
                $this->snapshot($coupon),
                $actor,
            );

            return $coupon->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Coupon $coupon, array $data, ?User $actor = null): Coupon
    {
        return DB::transaction(function () use ($coupon, $data, $actor): Coupon {
            $oldSnapshot = $this->snapshot($coupon);
            $updates = [];

            foreach ([
                'description',
                'discount_type',
                'discount_value',
                'max_discount_amount',
                'min_purchase_amount',
                'is_active',
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if (array_key_exists('code', $data)) {
                $updates['code'] = $this->normalizeCode((string) $data['code']);
            }

            foreach (['valid_from', 'valid_until'] as $dateField) {
                if (array_key_exists($dateField, $data)) {
                    $updates[$dateField] = $this->normalizeDate($data[$dateField]);
                }
            }

            $coupon->fill($updates);

            if ($coupon->isDirty()) {
                $coupon->save();
            }

            $coupon->refresh();
            $this->auditLog->record(
                'coupon.updated',
                $coupon,
                $oldSnapshot,
                $this->snapshot($coupon),
                $actor,
            );

            return $coupon;
        });
    }

    /**
     * @return array{id: int, code: string, discount_type: string, discount_value: string, discount: string}|null
     */
    public function apply(?string $code, string $subtotal): ?array
    {
        $normalized = $this->normalizeCode($code ?? '');

        if ($normalized === '') {
            return null;
        }

        $coupon = Coupon::query()->where('code', $normalized)->first();

        if ($coupon === null) {
            $this->fail('The coupon code is invalid.');
        }

        if (! $coupon->is_active) {
            $this->fail('The coupon code is inactive.');
        }

        $now = now();

        if ($coupon->valid_from !== null && $now->lt($coupon->valid_from)) {
            $this->fail('The coupon code is not active yet.');
        }

        if ($coupon->valid_until !== null && $now->gt($coupon->valid_until)) {
            $this->fail('The coupon code has expired.');
        }

        $minimumAmount = Money::normalize((string) $coupon->min_purchase_amount);

        if (Money::compare($subtotal, $minimumAmount) < 0) {
            $this->fail(
                'This coupon requires a minimum purchase of '.$minimumAmount.'.',
            );
        }

        $discount = match ($coupon->discount_type) {
            CouponDiscountType::Fixed => Money::normalize((string) $coupon->discount_value),
            CouponDiscountType::Percentage => Money::percentageOf(
                $subtotal,
                (string) $coupon->discount_value,
            ),
        };

        if ($coupon->max_discount_amount !== null) {
            $maximum = Money::normalize((string) $coupon->max_discount_amount);

            if (Money::compare($discount, $maximum) > 0) {
                $discount = $maximum;
            }
        }

        if (Money::compare($discount, $subtotal) > 0) {
            $discount = $subtotal;
        }

        if (Money::compare($discount, '0.00') < 0) {
            $discount = '0.00';
        }

        return [
            'id' => $coupon->getKey(),
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type->value,
            'discount_value' => $coupon->discount_value,
            'discount' => $discount,
        ];
    }

    private function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    private function normalizeDate(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([
            'coupon_code' => [$message],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Coupon $coupon): array
    {
        return [
            'code' => $coupon->code,
            'description' => $coupon->description,
            'discount_type' => $coupon->discount_type->value,
            'discount_value' => $coupon->discount_value,
            'max_discount_amount' => $coupon->max_discount_amount,
            'min_purchase_amount' => $coupon->min_purchase_amount,
            'valid_from' => $coupon->valid_from?->toIso8601String(),
            'valid_until' => $coupon->valid_until?->toIso8601String(),
            'is_active' => $coupon->is_active,
        ];
    }
}
