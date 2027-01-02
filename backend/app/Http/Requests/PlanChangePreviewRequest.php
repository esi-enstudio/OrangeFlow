<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PlanChangePreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('subscriptions.view') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['required', 'string', Rule::in(['monthly', 'quarterly', 'yearly'])],
            'coupon_code' => ['nullable', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'billing_cycle' => is_string($this->billing_cycle)
                ? strtolower(trim($this->billing_cycle))
                : $this->billing_cycle,
            'coupon_code' => is_string($this->coupon_code)
                ? trim($this->coupon_code)
                : $this->coupon_code,
        ]);
    }
}
