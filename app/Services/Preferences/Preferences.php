<?php

namespace App\Services\Preferences;

use App\Enums\FontSizePreference;
use App\Enums\OnboardingAction;
use App\Enums\ThemePreference;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Practice\PracticeContext;

/**
 * Reads and changes a user's preferences (Phase 15, D2–D6): theme, text size and onboarding state. The row is made on the
 * first change. The dashboard is fixed (owner rule 2026-12-16): every widget of the role in registry order and the role's
 * default quick actions, each with the server's availability.
 */
class Preferences
{
    public function __construct(
        private readonly CapabilityResolver $capabilities,
        private readonly DashboardWidgets $widgets,
        private readonly QuickActions $actions,
        private readonly Onboarding $onboarding,
    ) {}

    public function row(User $user): ?UserPreference
    {
        return $user->relationLoaded('preference') ? $user->preference : $user->preference()->first();
    }

    /**
     * Theme and text size only, for auth/me (clients apply them at start-up).
     *
     * @return array{theme: string, font_size: string}
     */
    public function display(User $user): array
    {
        $row = $this->row($user);

        return [
            'theme' => ($row?->theme ?? ThemePreference::System)->value,
            'font_size' => ($row?->font_size ?? FontSizePreference::Default)->value,
        ];
    }

    /** @return array<string, mixed> GET /account/preferences */
    public function payload(User $user): array
    {
        $can = $this->capabilities->for($user);
        $row = $this->row($user);

        return [
            ...$this->display($user),
            'dashboard' => [
                'widgets' => $this->widgets->describe($can),
            ],
            'quick_actions' => [
                'selected' => $this->actions->defaults($can->role),
                'catalogue' => $this->actions->catalogue($can),
            ],
            'onboarding' => $this->onboarding->payload($can, $row?->onboarding),
        ];
    }

    /**
     * The advocate's quick actions (the role's defaults), each with its availability (dashboard payload).
     *
     * @param  PracticeContext|false|null  $practice  the dashboard's own context (false = resolve it)
     * @return array<int, array{key: string, available: bool, module: string|null, reason: string|null}>
     */
    public function quickActions(User $user, PracticeContext|false|null $practice = false): array
    {
        $can = $this->capabilities->for($user, $practice);

        return array_map(fn (string $key) => $this->actions->describe($key, $can), $this->actions->defaults($can->role));
    }

    /** @param  array<string, mixed>  $data  validated PATCH body */
    public function update(User $user, array $data): void
    {
        $row = $this->row($user) ?? new UserPreference(['user_id' => $user->id]);

        if (isset($data['theme'])) {
            $row->theme = ThemePreference::from($data['theme']);
        }
        if (isset($data['font_size'])) {
            $row->font_size = FontSizePreference::from($data['font_size']);
        }
        $this->save($user, $row);
    }

    /** PATCH /account/onboarding (the controller has checked that a "seen" tip is not an action step). */
    public function onboarding(User $user, OnboardingAction $action, ?string $tip = null): void
    {
        $role = CapabilityResolver::roleOf($user);
        $row = $this->row($user) ?? new UserPreference(['user_id' => $user->id]);
        $state = $row->onboarding ?? [];
        $now = now()->toIso8601String();

        switch ($action) {
            case OnboardingAction::Dismiss:
                $state['dismissed_at'] = $now;
                break;
            case OnboardingAction::Resume:
                $state['dismissed_at'] = null;
                break;
            case OnboardingAction::Replay:
                $state = ['dismissed_at' => null, 'completed_at' => null, 'seen_steps' => [], 'seen_tips' => []];
                break;
            case OnboardingAction::Complete:
                $state['completed_at'] = $now;
                break;
            case OnboardingAction::Seen:
                $list = $this->onboarding->isSeenStep($role, (string) $tip) ? 'seen_steps' : 'seen_tips';
                $items = array_values(array_unique([...((array) ($state[$list] ?? [])), (string) $tip]));
                $state[$list] = array_slice($items, -Onboarding::MAX_TIPS);
                break;
        }
        $row->onboarding = $state;
        $this->save($user, $row);
    }

    private function save(User $user, UserPreference $row): void
    {
        $row->save();
        $user->setRelation('preference', $row);
    }
}
