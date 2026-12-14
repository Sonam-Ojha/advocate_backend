<?php

namespace App\Http\Requests\Account;

use App\Enums\OnboardingAction;
use App\Services\Preferences\CapabilityResolver;
use App\Services\Preferences\Onboarding;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /account/onboarding (Phase 15): `{action: dismiss|resume|replay|complete|seen, tip?: key}`.
 * `tip` (required for "seen") is an intro step of the user's role or a tip identifier; steps done
 * by real actions (first client, first case, …) can never be marked seen.
 */
class OnboardingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $role = CapabilityResolver::roleOf($this->user());

        return [
            'action' => ['required', 'string', Rule::in(OnboardingAction::values())],
            'tip' => [
                'nullable', 'required_if:action,seen', 'string', 'regex:'.Onboarding::TIP_PATTERN,
                function (string $attribute, mixed $value, Closure $fail) use ($role) {
                    if (is_string($value) && app(Onboarding::class)->isActionStep($role, $value)) {
                        $fail(__('preferences.errors.action_step'));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'action.in' => __('preferences.errors.onboarding_action'),
            'tip.required_if' => __('preferences.errors.tip_required'),
            'tip.regex' => __('preferences.errors.tip'),
        ];
    }
}
