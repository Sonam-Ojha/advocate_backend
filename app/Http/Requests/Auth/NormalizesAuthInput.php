<?php

namespace App\Http\Requests\Auth;

use App\Support\PhoneNumber;
use Illuminate\Support\Str;

/**
 * Normalizes phone numbers to E.164 and emails to lower case before validation.
 */
trait NormalizesAuthInput
{
    protected function prepareForValidation(): void
    {
        $merge = [];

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

    /** E.164 phone rule. */
    protected function phoneRules(bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'];
    }

    /**
     * @return array<int, string>
     */
    protected function localeRules(): array
    {
        return ['nullable', 'string', 'in:'.implode(',', array_keys(config('legalworkspace.localization.supported_locales')))];
    }

    /**
     * Shared rules for advocate/client self-registration.
     *
     * @return array<string, mixed>
     */
    protected function registrationRules(): array
    {
        $verificationRequired = (bool) config('legalworkspace.auth.advocate_verification_required');
        $professional = $verificationRequired ? 'required_if:role,advocate' : 'nullable';

        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'role' => ['required', 'string', 'in:advocate,client'],
            'locale' => $this->localeRules(),
            'enrollment_number' => [$professional, 'nullable', 'string', 'max:50'],
            'bar_council' => [$professional, 'nullable', 'string', 'max:120'],
            'device_name' => ['nullable', 'string', 'max:100'],
            // Phase 18: a client portal invitation link token (clients only); see RegisterController.
            'invitation_token' => ['nullable', 'string', 'max:128', 'prohibited_unless:role,client'],
        ];
    }
}
