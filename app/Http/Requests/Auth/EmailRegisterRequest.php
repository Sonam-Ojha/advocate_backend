<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class EmailRegisterRequest extends FormRequest
{
    use NormalizesAuthInput;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->registrationRules(),
            'email' => ['required', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', 'max:128', Password::defaults()],
        ];
    }
}
