<?php

namespace App\Http\Requests;

use App\Enums\CouponDiscountType;
use App\Models\Coupon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCouponRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    protected function prepareForValidation(): void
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
    public function rules(): array
    {
        $coupon = $this->route('coupon');
        $couponId = $coupon instanceof Coupon ? $coupon->getKey() : null;

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:64',
                'regex:/^[A-Z0-9][A-Z0-9_-]*$/',
                Rule::unique('coupons', 'code')->ignore($couponId),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'discount_type' => ['sometimes', 'required', 'string', Rule::enum(CouponDiscountType::class)],
            'discount_value' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'max_discount_amount' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'min_purchase_amount' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'valid_from' => ['sometimes', 'nullable', 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateCouponRules($validator),
        ];
    }

    private function validateCouponRules(Validator $validator): void
    {
        $coupon = $this->route('coupon');
        $existingType = $coupon instanceof Coupon ? $coupon->discount_type->value : null;
        $type = $this->input('discount_type', $existingType);

        if (
            $type === CouponDiscountType::Percentage->value
            && is_numeric($this->input('discount_value'))
            && bccomp((string) $this->input('discount_value'), '100', 2) === 1
        ) {
            $validator->errors()->add(
                'discount_value',
                'Percentage discount may not be greater than 100.',
            );
        }

        $validFrom = $this->input('valid_from', $coupon instanceof Coupon ? $coupon->valid_from?->toDateTimeString() : null);
        $validUntil = $this->input('valid_until', $coupon instanceof Coupon ? $coupon->valid_until?->toDateTimeString() : null);

        if (is_string($validFrom) && $validFrom !== '' && is_string($validUntil) && $validUntil !== '') {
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
