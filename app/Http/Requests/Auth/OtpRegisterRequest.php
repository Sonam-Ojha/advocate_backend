<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class OtpRegisterRequest extends FormRequest
{
    use NormalizesAuthInput;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->registrationRules(),
            'phone' => [...$this->phoneRules(), 'unique:users,phone'],
            'code' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'email' => ['nullable', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
        ];
    }
}
