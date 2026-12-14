<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdatePasswordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // OTP-only accounts can set a first password without a current one.
            'current_password' => [$this->user()->hasPassword() ? 'required' : 'nullable', 'string', 'max:128'],
            'password' => ['required', 'string', 'confirmed', 'max:128', Password::defaults()],
        ];
    }
}
