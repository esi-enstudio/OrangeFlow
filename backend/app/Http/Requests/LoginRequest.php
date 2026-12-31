<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        $fail('Enter a valid email address or phone number.');

                        return;
                    }

                    $identifier = trim($value);
                    $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
                    $isPhone = preg_match('/^[0-9]{6,30}$/', $identifier) === 1;

                    if (! $isEmail && ! $isPhone) {
                        $fail('Enter a valid email address or phone number.');
                    }
                },
            ],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }
}
