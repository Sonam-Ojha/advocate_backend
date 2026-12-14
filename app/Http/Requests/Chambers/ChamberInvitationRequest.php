<?php

namespace App\Http\Requests\Chambers;

use App\Enums\MembershipRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Invite someone to a chamber: mobile number (E.164) or email, a role, an optional message. */
class ChamberInvitationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['contact', 'message'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' && $field === 'message' ? null : $value]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'max:191'],
            'role' => ['required', Rule::in(array_map(fn (MembershipRole $r) => $r->value, MembershipRole::assignable()))],
            'message' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
