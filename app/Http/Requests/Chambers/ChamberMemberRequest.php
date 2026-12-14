<?php

namespace App\Http\Requests\Chambers;

use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Change a member's role and / or custom permissions (null = the role's permissions). */
class ChamberMemberRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'role' => ['sometimes', 'required', Rule::in(array_map(fn (MembershipRole $r) => $r->value, MembershipRole::assignable()))],
            'permissions' => ['sometimes', 'nullable', 'array', 'max:'.count(ChamberPermission::cases())],
            'permissions.*' => ['string', 'distinct', Rule::in(ChamberPermission::values())],
        ];
    }
}
