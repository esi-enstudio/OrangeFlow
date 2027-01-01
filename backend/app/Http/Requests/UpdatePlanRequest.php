<?php

namespace App\Http\Requests;

use App\Enums\BillingCycle;
use App\Http\Requests\Concerns\ValidatesPlanInput;
use App\Models\Plan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePlanRequest extends FormRequest
{
    use ValidatesPlanInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $plan = $this->route('plan');

        return $plan instanceof Plan
            && ($this->user()?->can('update', $plan) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->preparePlanInput();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $plan = $this->route('plan');
        $planId = $plan instanceof Plan ? $plan->getKey() : null;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('plans', 'slug')->ignore($planId),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_popular' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'prices' => ['sometimes', 'array', 'list', 'max:3'],
            'prices.*' => ['required', 'array'],
            'prices.*.billing_cycle' => [
                'required',
                'string',
                Rule::enum(BillingCycle::class),
                'distinct',
            ],
            'prices.*.price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'prices.*.discount' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'prices.*.duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'feature_ids' => ['sometimes', 'array', 'list'],
            'feature_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('features', 'id'),
            ],
            'limits' => ['sometimes', 'array', 'max:50'],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validatePlanBusinessRules($validator),
        ];
    }
}
