<?php

namespace App\Http\Requests;

use App\Models\House;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRoleRequest extends FormRequest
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
        $roleId = $this->route('role');

        return [
            'name' => [
                $this->isMethod('post') ? 'required' : 'sometimes',
                'string',
                'max:255',
                Rule::unique('roles', 'name')
                    ->where('house_id', $houseId)
                    ->where('guard_name', 'web')
                    ->ignore($roleId),
            ],
            'permission_ids' => ['sometimes', 'array', 'list'],
            'permission_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('permissions', 'id')->where('guard_name', 'web'),
            ],
        ];
    }
}
