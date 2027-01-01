<?php

namespace App\Http\Requests;

use App\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('payments.view') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('status'))) {
            $status = trim($this->input('status'));
            $input['status'] = $status === '' ? null : strtolower($status);
        }

        if (is_string($this->input('order_id'))) {
            $orderId = trim($this->input('order_id'));
            $input['order_id'] = $orderId === '' ? null : $orderId;
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'string', Rule::enum(PaymentStatus::class)],
            'order_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
