<?php

namespace App\Http\Requests;

use App\Models\House;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncMemberAccessRequest extends FormRequest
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
        $house = $this->route('house');
        $houseId = $house instanceof House ? $house->getTenantKey() : $house;

        return [
            'role_ids' => ['required', 'array', 'list', 'min:1'],
            'role_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('roles', 'id')
                    ->where('house_id', $houseId)
                    ->where('guard_name', 'web'),
            ],
            'permission_ids' => ['present', 'array', 'list'],
            'permission_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('permissions', 'id')->where('guard_name', 'web'),
            ],
        ];
    }
}
