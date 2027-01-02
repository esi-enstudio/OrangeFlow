<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethodType;
use App\Http\Requests\Concerns\NormalizesPaymentMethodInput;
use App\Models\PaymentMethod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentMethodRequest extends FormRequest
{
    use NormalizesPaymentMethodInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $method = $this->route('paymentMethod');

        return $method instanceof PaymentMethod
            && ($this->user()?->can('update', $method) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePaymentMethodInput();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'payment_type' => ['sometimes', 'required', 'string', Rule::enum(PaymentMethodType::class)],
            'account_number' => ['sometimes', 'required', 'string', 'max:100'],
            'account_type' => ['sometimes', 'required', 'string', 'max:100'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
