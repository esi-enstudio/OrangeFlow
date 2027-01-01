<?php

namespace App\Http\Requests;

use App\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexAdminPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('status'))) {
            $status = trim($this->input('status'));
            $input['status'] = $status === '' ? null : strtolower($status);
        }

        if (is_string($this->input('house_id'))) {
            $houseId = trim($this->input('house_id'));
            $input['house_id'] = $houseId === '' ? null : $houseId;
        }

        if (is_string($this->input('order_id'))) {
            $orderId = trim($this->input('order_id'));
            $input['order_id'] = $orderId === '' ? null : $orderId;
        }

        if (is_string($this->input('transaction_id'))) {
            $transactionId = trim($this->input('transaction_id'));
            $input['transaction_id'] = $transactionId === '' ? null : strtoupper($transactionId);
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
            'house_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'order_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'transaction_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
