<?php

namespace App\Http\Requests\Account;

use App\Enums\FontSizePreference;
use App\Enums\ThemePreference;
use App\Services\Preferences\CapabilityResolver;
use App\Services\Preferences\DashboardWidgets;
use App\Services\Preferences\QuickActions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /account/preferences (Phase 15):
 * `{theme?, font_size?, dashboard?: {widgets: [{key, visible}]}, quick_actions?: {selected: [key…]}}`.
 * Widget and action keys must come from the registry of the user's role (unknown or repeated → 422).
 */
class UpdatePreferencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $role = CapabilityResolver::roleOf($this->user());
        $widgets = app(DashboardWidgets::class)->keys($role);
        $actions = app(QuickActions::class)->keys($role);

        return [
            'theme' => ['sometimes', 'string', Rule::in(ThemePreference::values())],
            'font_size' => ['sometimes', 'string', Rule::in(FontSizePreference::values())],
            'dashboard' => ['sometimes', 'array:widgets'],
            'dashboard.widgets' => ['required_with:dashboard', 'array', 'list', 'max:'.max(1, count($widgets))],
            'dashboard.widgets.*' => ['array:key,visible'],
            'dashboard.widgets.*.key' => ['required', 'string', 'distinct', Rule::in($widgets)],
            'dashboard.widgets.*.visible' => ['required', 'boolean'],
            'quick_actions' => ['sometimes', 'array:selected'],
            'quick_actions.selected' => ['present_with:quick_actions', 'array', 'list', 'max:'.count(QuickActions::CATALOGUE)],
            'quick_actions.selected.*' => ['string', 'distinct', Rule::in($actions)],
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
            'dashboard.widgets.*.key.in' => __('preferences.errors.unknown_widget'),
            'dashboard.widgets.*.key.distinct' => __('preferences.errors.repeated_widget'),
            'quick_actions.selected.*.in' => __('preferences.errors.unknown_action'),
            'quick_actions.selected.*.distinct' => __('preferences.errors.repeated_action'),
        ];
    }
}
