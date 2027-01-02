<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $houseId = $this->input('house_id');
        $houseId = is_string($houseId) ? trim($houseId) : null;
        $hasHouse = $houseId !== null && $houseId !== '';

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email'),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:30',
                'regex:/^[0-9]{6,30}$/',
                Rule::unique('users', 'phone'),
            ],
            'password' => [
                'required',
                'string',
                'max:255',
                'confirmed',
                Password::min(8)->letters()->numbers(),
            ],
            'house_id' => [
                'nullable',
                'string',
                Rule::exists('tenants', 'id')->where('is_active', true),
            ],
            'role_id' => [
                Rule::prohibitedIf(! $hasHouse),
                Rule::requiredIf($hasHouse),
                'nullable',
                'integer',
                Rule::exists('roles', 'id')
                    ->where('guard_name', 'web')
                    ->where('house_id', $houseId ?? ''),
            ],
        ];
    }
}
