<?php

namespace App\Http\Requests\Chambers;

use App\Enums\ChamberPermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The permission list of a role in one chamber. */
class RolePermissionsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'permissions' => ['present', 'array', 'max:'.count(ChamberPermission::cases())],
            'permissions.*' => ['string', 'distinct', Rule::in(ChamberPermission::values())],
        ];
    }
}
