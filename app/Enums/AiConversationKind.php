<?php

namespace App\Enums;

/**
 * What an AI conversation is about (Phase 10, docs/LEGAL_AI.md). Case and
 * document conversations carry confidential practice data and run on local
 * providers only.
 */
enum AiConversationKind: string
{
    case General = 'general';
    case Case = 'case';
    case Document = 'document';

    /** Whether the prompt carries practice data (local providers only). */
    public function confidential(): bool
    {
        return $this !== self::General;
    }

    /** @return list<AiAction> */
    public function actions(): array
    {
        return array_values(array_filter(AiAction::cases(), fn (AiAction $a) => $a->kind() === $this));
    }
}
