<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ResetPasswordRequest extends FormRequest
{
    use NormalizesAuthInput;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The website's link carries `token`; the app sends the emailed `code` (#198).
            'token' => ['required_without:code', 'nullable', 'string', 'max:255'],
            'code' => ['required_without:token', 'nullable', 'string', 'max:12'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'confirmed', 'max:128', Password::defaults()],
        ];
    }
}
