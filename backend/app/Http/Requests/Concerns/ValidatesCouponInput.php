<?php

namespace App\Http\Requests\Concerns;

use App\Enums\CouponDiscountType;
use App\Models\Coupon;
use App\Support\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesCouponInput
{
    protected function prepareCouponInput(): void
    {
        $input = [];

        if (is_string($this->input('code'))) {
            $input['code'] = strtoupper(trim($this->input('code')));
        }

        if (is_string($this->input('discount_type'))) {
            $input['discount_type'] = strtolower(trim($this->input('discount_type')));
        }

        if (is_string($this->input('description'))) {
            $description = trim($this->input('description'));
            $input['description'] = $description === '' ? null : $description;
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function couponRules(?Coupon $coupon = null): array
    {
        $presence = $coupon === null ? ['required'] : ['sometimes', 'required'];
        $codeUnique = Rule::unique('coupons', 'code');

        if ($coupon !== null) {
            $codeUnique->ignore($coupon->getKey());
        }

        return [
            'code' => [
                ...$presence,
                'string',
                'max:64',
                'regex:/^[A-Z0-9][A-Z0-9_-]*$/',
                $codeUnique,
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'discount_type' => [
                ...$presence,
                'string',
                Rule::enum(CouponDiscountType::class),
            ],
            'discount_value' => [
                ...$presence,
                'numeric',
                'decimal:0,2',
                'gt:0',
                'max:9999999999.99',
            ],
            'max_discount_amount' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'min_purchase_amount' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'valid_from' => ['sometimes', 'nullable', 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function validateCouponRules(Validator $validator, ?Coupon $coupon = null): void
    {
        $type = $this->input('discount_type', $coupon?->discount_type?->value);
        $discountValue = $this->input('discount_value', $coupon?->discount_value);

        $hasNumericDiscountValue = is_string($discountValue)
            || is_int($discountValue)
            || is_float($discountValue);

        if ($type === CouponDiscountType::Percentage->value && $hasNumericDiscountValue) {
            $discountValue = trim((string) $discountValue);

            if (
                preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)$/', $discountValue) === 1
                && Money::compare($discountValue, '100') > 0
            ) {
                $validator->errors()->add(
                    'discount_value',
                    'Percentage discount may not be greater than 100.',
                );
            }
        }

        $validFrom = $this->input('valid_from', $coupon?->valid_from?->toDateTimeString());
        $validUntil = $this->input('valid_until', $coupon?->valid_until?->toDateTimeString());

        if (
            is_string($validFrom)
            && trim($validFrom) !== ''
            && is_string($validUntil)
            && trim($validUntil) !== ''
        ) {
            try {
                if (Carbon::parse($validUntil)->lt(Carbon::parse($validFrom))) {
                    $validator->errors()->add(
                        'valid_until',
                        'The valid until date must be after or equal to the valid from date.',
                    );
                }
            } catch (\Throwable) {
                // Date parsing errors are already reported by the date rules.
            }
        }
    }
}
