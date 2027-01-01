<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethodType;
use App\Models\PaymentMethod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentMethodRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', PaymentMethod::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('name'))) {
            $input['name'] = trim($this->input('name'));
        }

        if (is_string($this->input('payment_type'))) {
            $input['payment_type'] = strtolower(trim($this->input('payment_type')));
        }

        if (is_string($this->input('account_number'))) {
            $input['account_number'] = trim($this->input('account_number'));
        }

        if (is_string($this->input('account_type'))) {
            $input['account_type'] = trim($this->input('account_type'));
        }

        if (is_string($this->input('instructions'))) {
            $instructions = trim($this->input('instructions'));
            $input['instructions'] = $instructions === '' ? null : $instructions;
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'payment_type' => ['required', 'string', Rule::enum(PaymentMethodType::class)],
            'account_number' => ['required', 'string', 'max:100'],
            'account_type' => ['required', 'string', 'max:100'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'logo' => [
                'sometimes',
                'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:'.(int) config('billing.payment_method_logo_max_size_kb', 2048),
                'dimensions:max_width=2048,max_height=2048',
            ],
        ];
    }
}
