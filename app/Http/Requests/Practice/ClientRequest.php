<?php

namespace App\Http\Requests\Practice;

use App\Enums\ClientType;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Create (POST) or update (PATCH, partial) a client. */
class ClientRequest extends FormRequest
{
    private function creating(): bool
    {
        return $this->isMethod('post');
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['phone', 'alternate_phone'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $raw = trim($this->input($field));
                $merge[$field] = $raw === '' ? null : (PhoneNumber::normalize($raw) ?? $raw);
            }
        }
        if ($this->has('email') && is_string($this->input('email'))) {
            $email = Str::lower(trim($this->input('email')));
            $merge['email'] = $email === '' ? null : $email;
        }
        foreach (['name', 'address', 'city', 'state', 'pincode', 'internal_notes'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' && $field !== 'name' ? null : $value;
            }
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sometimes = $this->creating() ? [] : ['sometimes'];
        $phone = ['nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'];

        return [
            'type' => [...$sometimes, 'required', Rule::enum(ClientType::class)],
            'name' => [...$sometimes, 'required', 'string', 'min:2', 'max:150'],
            'phone' => [...$sometimes, ...$phone],
            'alternate_phone' => [...$sometimes, ...$phone],
            'email' => [...$sometimes, 'nullable', 'string', 'email:rfc', 'max:191'],
            'address' => [...$sometimes, 'nullable', 'string', 'max:500'],
            'city' => [...$sometimes, 'nullable', 'string', 'max:100'],
            'state' => [...$sometimes, 'nullable', 'string', 'max:100'],
            'pincode' => [...$sometimes, 'nullable', 'string', 'regex:/^\d{6}$/'],
            'preferred_locale' => [...$sometimes, 'required', 'string', Rule::in(array_keys(config('legalworkspace.localization.supported_locales')))],
            'internal_notes' => [...$sometimes, 'nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => __('practice.validation.phone'),
            'alternate_phone.regex' => __('practice.validation.phone'),
            'pincode.regex' => __('practice.validation.pincode'),
        ];
    }
}
