<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

/** A device's Expo / FCM push token. */
class PushTokenRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'min:10', 'max:255', 'regex:/^[\w\-\[\]:.]+$/'],
            'platform' => [$this->isMethod('delete') ? 'nullable' : 'required', 'in:ios,android'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
