<?php

namespace App\Http\Requests\Account;

use App\Enums\FontSizePreference;
use App\Enums\ThemePreference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /account/preferences (Phase 15): `{theme?, font_size?}`. The dashboard layout and quick actions cannot be changed
 * (owner rule 2026-12-16).
 */
class UpdatePreferencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'theme' => ['sometimes', 'string', Rule::in(ThemePreference::values())],
            'font_size' => ['sometimes', 'string', Rule::in(FontSizePreference::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'theme.in' => __('preferences.errors.theme'),
            'font_size.in' => __('preferences.errors.font_size'),
        ];
    }
}
