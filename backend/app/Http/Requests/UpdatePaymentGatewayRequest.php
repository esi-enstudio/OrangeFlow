<?php

namespace App\Http\Requests;

use App\Enums\GatewayMode;
use App\Services\PaymentGatewayManager;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        foreach (['name', 'merchant_id', 'driver'] as $field) {
            if (is_string($this->input($field))) {
                $input[$field] = trim($this->input($field));
            }
        }

        if (is_string($this->input('mode'))) {
            $input['mode'] = strtolower(trim($this->input('mode')));
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $drivers = app(PaymentGatewayManager::class)->driverKeys();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'driver' => ['sometimes', 'required', 'string', Rule::in($drivers)],
            'merchant_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
            'mode' => ['sometimes', 'string', Rule::enum(GatewayMode::class)],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
