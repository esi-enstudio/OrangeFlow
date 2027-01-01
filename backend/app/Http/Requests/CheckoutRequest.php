<?php

namespace App\Http\Requests;

use App\Enums\BillingCycle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('plans.view') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('billing_cycle'))) {
            $input['billing_cycle'] = strtolower(trim($this->input('billing_cycle')));
        }

        if (is_string($this->input('coupon_code'))) {
            $coupon = trim($this->input('coupon_code'));
            $input['coupon_code'] = $coupon === '' ? null : $coupon;
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')],
            'billing_cycle' => ['required', 'string', Rule::enum(BillingCycle::class)],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
