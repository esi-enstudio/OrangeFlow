<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class InitiateGatewayCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('payments.submit') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'payment_gateway_id' => ['required', 'integer', 'exists:payment_gateways,id'],
        ];
    }
}
