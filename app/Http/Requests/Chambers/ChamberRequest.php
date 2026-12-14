<?php

namespace App\Http\Requests\Chambers;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** Create (POST) or edit (PATCH, partial) a chamber. */
class ChamberRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['name', 'description', 'city', 'court'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' && $field !== 'name' ? null : $value;
            }
        }
        if ($this->has('phone') && is_string($this->input('phone'))) {
            $raw = trim($this->input('phone'));
            $merge['phone'] = $raw === '' ? null : (PhoneNumber::normalize($raw) ?? $raw);
        }
        if ($this->has('email') && is_string($this->input('email'))) {
            $email = Str::lower(trim($this->input('email')));
            $merge['email'] = $email === '' ? null : $email;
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
        $sometimes = $this->isMethod('post') ? [] : ['sometimes'];

        return [
            'name' => [...$sometimes, 'required', 'string', 'min:3', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'court' => ['sometimes', 'nullable', 'string', 'max:150'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:191'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
        ];
    }
}
