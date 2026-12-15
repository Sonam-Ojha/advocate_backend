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
        $rules = $this->registrationRules();
        // Owner rule 2026-12-15: an advocate signs up with the mobile number and OTP only; name, email and professional
        // details follow on the profile step (PATCH account/profile, account/advocate-profile). Clients still give a name.
        $rules['name'] = ['required_unless:role,advocate', 'nullable', 'string', 'min:2', 'max:120'];
        $rules['enrollment_number'] = ['nullable', 'string', 'max:50'];
        $rules['bar_council'] = ['nullable', 'string', 'max:120'];

        return [
            ...$rules,
            'phone' => [...$this->phoneRules(), 'unique:users,phone'],
            'code' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'email' => ['nullable', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
        ];
    }
}
