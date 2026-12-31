<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SelectHouseContextRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'house_id' => ['required', 'string'],
        ];
    }
}
