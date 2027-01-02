<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPlanInput;
use App\Models\Plan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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

        return $this->planRules($planId, updating: true);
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
