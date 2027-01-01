<?php

namespace App\Http\Requests;

use App\Models\PaymentMethod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('payments.submit') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('amount'))) {
            $input['amount'] = trim($this->input('amount'));
        }

        if (is_string($this->input('transaction_id'))) {
            $input['transaction_id'] = strtoupper(trim($this->input('transaction_id')));
        }

        if (is_string($this->input('sender_number'))) {
            $sender = trim($this->input('sender_number'));
            $input['sender_number'] = $sender === '' ? null : $sender;
        }

        if (is_string($this->input('payment_date'))) {
            $input['payment_date'] = trim($this->input('payment_date'));
        }

        if (is_string($this->input('note'))) {
            $note = trim($this->input('note'));
            $input['note'] = $note === '' ? null : $note;
        }

        $this->merge($input);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $screenshotRequired = (bool) config('billing.payment_screenshot_required', true);

        return [
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'sender_number' => ['nullable', 'string', 'max:50'],
            'transaction_id' => ['required', 'string', 'max:100'],
            'payment_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'screenshot' => [
                $screenshotRequired ? 'required' : 'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:'.(int) config('billing.payment_proof_max_size_kb', 5120),
                'dimensions:max_width=4096,max_height=4096',
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateSenderNumber($validator),
        ];
    }

    private function validateSenderNumber(Validator $validator): void
    {
        $methodId = $this->input('payment_method_id');

        if (! is_numeric($methodId)) {
            return;
        }

        $method = PaymentMethod::query()->find((int) $methodId);

        if ($method === null || ! $method->requiresSenderNumber()) {
            return;
        }

        if ($this->input('sender_number') === null) {
            $validator->errors()->add(
                'sender_number',
                'Sender number is required for this payment method.',
            );
        }
    }
}
