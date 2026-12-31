<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignHouseMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }
}
