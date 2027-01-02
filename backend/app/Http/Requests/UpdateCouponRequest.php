<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesCouponInput;
use App\Models\Coupon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCouponRequest extends FormRequest
{
    use ValidatesCouponInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareCouponInput();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $coupon = $this->route('coupon');

        return $this->couponRules($coupon instanceof Coupon ? $coupon : null);
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        $coupon = $this->route('coupon');

        return [
            fn (Validator $validator) => $this->validateCouponRules(
                $validator,
                $coupon instanceof Coupon ? $coupon : null,
            ),
        ];
    }
}
