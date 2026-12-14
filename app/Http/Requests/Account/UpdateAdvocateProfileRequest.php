<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAdvocateProfileRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'enrollment_number' => ['nullable', 'string', 'max:50'],
            'bar_council' => ['nullable', 'string', 'max:120'],
        ];
    }
}
