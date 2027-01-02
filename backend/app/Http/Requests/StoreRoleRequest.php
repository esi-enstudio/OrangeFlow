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
        if ($houseId === null) {
            $houseId = $this->input('house_id');
        }
        $roleId = $this->route('role');

        return [
            'house_id' => [
                $house === null && $this->isMethod('post') ? 'required' : 'sometimes',
                'string',
                Rule::exists('tenants', 'id')->where(fn ($query) => $query->whereNull('archived_at')),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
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
