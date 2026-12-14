<?php

namespace App\Services\Preferences;

use App\Services\Documents\DocumentAccess;
use App\Services\Hearings\HearingAccess;
use App\Services\Messaging\ConversationAccess;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;

/**
 * Role-based onboarding checklist (Phase 15, D6). "action" steps are done by real work, detected
 * from records the person can already see through the access services (the selected practice for
 * advocates, the linked cases for clients); "seen" steps are done when the client app reports
 * that the person saw the introduction. Nothing is ever created here: no demonstration records.
 */
class Onboarding
{
    public const ACTION = 'action';

    public const SEEN = 'seen';

    /** Step key → kind, in display order. */
    public const STEPS = [
        'advocate' => [
            'welcome' => self::SEEN,
            'profile' => self::ACTION,
            'dashboard_tour' => self::SEEN,
            'first_client' => self::ACTION,
            'first_case' => self::ACTION,
            'first_hearing' => self::ACTION,
            'first_document' => self::ACTION,
            'ai_intro' => self::SEEN,
            'chat_intro' => self::SEEN,
            'notification_settings' => self::SEEN,
        ],
        'client' => [
            'profile' => self::SEEN,
            'case_access' => self::ACTION,
            'hearing_info' => self::SEEN,
            'advocate_chat' => self::ACTION,
            'documents_notifications' => self::SEEN,
        ],
    ];

    /** Tip keys are short identifiers chosen by the clients (e.g. "search_shortcut"). */
    public const TIP_PATTERN = '/^[a-z][a-z0-9_.]{0,59}$/';

    public const MAX_TIPS = 100;

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly HearingAccess $hearings,
        private readonly DocumentAccess $documents,
        private readonly ClientPortalAccess $portal,
        private readonly ConversationAccess $conversations,
    ) {}

    /** @return array<string, string> step key → kind */
    public function steps(string $role): array
    {
        return self::STEPS[$role] ?? [];
    }

    public function isActionStep(string $role, string $key): bool
    {
        return ($this->steps($role)[$key] ?? null) === self::ACTION;
    }

    public function isSeenStep(string $role, string $key): bool
    {
        return ($this->steps($role)[$key] ?? null) === self::SEEN;
    }

    /**
     * @param  array<string, mixed>|null  $state  stored onboarding JSON
     * @return array<string, mixed>
     */
    public function payload(Capabilities $can, ?array $state): array
    {
        $seen = $this->list($state['seen_steps'] ?? []);
        $steps = [];
        foreach ($this->steps($can->role) as $key => $kind) {
            $steps[] = [
                'key' => $key,
                'kind' => $kind,
                'done' => $kind === self::SEEN ? in_array($key, $seen, true) : $this->detect($key, $can),
            ];
        }
        $done = count(array_filter($steps, fn (array $step) => $step['done']));

        return [
            'role' => $can->role,
            'steps' => $steps,
            'progress' => ['done' => $done, 'total' => count($steps)],
            'dismissed_at' => $state['dismissed_at'] ?? null,
            'completed_at' => $state['completed_at'] ?? null,
            'seen_tips' => $this->list($state['seen_tips'] ?? []),
        ];
    }

    /** Whether the real action behind a step has happened (records visible to the person only). */
    private function detect(string $key, Capabilities $can): bool
    {
        $user = $can->user;
        $context = $can->practice;

        return match ($key) {
            'profile' => filled($user->advocateProfile?->enrollment_number) && filled($user->advocateProfile?->bar_council),
            'first_client' => $context !== null && $this->practice->clients($context)->exists(),
            'first_case' => $context !== null && $this->practice->cases($context)->exists(),
            'first_hearing' => $context !== null && $this->hearings->hearings($context)->exists(),
            'first_document' => $context !== null && $this->documents->documents($context)->exists(),
            'case_access' => $this->portal->cases($user)->exists(),
            'advocate_chat' => $this->conversations->memberships($user)->exists(),
            default => false,
        };
    }

    /** @return array<int, string> */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
