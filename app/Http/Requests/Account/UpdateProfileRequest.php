<?php

namespace App\Http\Requests\Account;

use App\Http\Requests\Auth\NormalizesAuthInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProfileRequest extends FormRequest
{
    use NormalizesAuthInput;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:191', Rule::unique('users', 'email')->ignore($this->user()->id)],
            'locale' => ['sometimes', 'required', ...array_slice($this->localeRules(), 1)],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                // Keep at least one way to sign in.
                $user = $this->user();
                if ($this->has('email') && $this->input('email') === null && $user->phone === null) {
                    $validator->errors()->add('email', __('auth_api.email_required_without_phone'));
                }
            },
        ];
    }
}
