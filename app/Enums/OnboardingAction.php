<?php

namespace App\Enums;

/** What PATCH /account/onboarding does (Phase 15, D6). */
enum OnboardingAction: string
{
    /** Hide the checklist (skip); progress is kept. */
    case Dismiss = 'dismiss';
    /** Show a dismissed checklist again. */
    case Resume = 'resume';
    /** Start the intro again from settings: seen steps and tips are cleared; real-action steps stay done. */
    case Replay = 'replay';
    /** The user finished the checklist. */
    case Complete = 'complete';
    /** Marks an intro step or a tip as seen (`tip` names it). */
    case Seen = 'seen';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $a) => $a->value, self::cases());
    }
}
