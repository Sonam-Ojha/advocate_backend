<?php

namespace App\Enums;

/** Moderator actions recorded in moderation_actions (Phase 14). */
enum ModerationActionType: string
{
    case RemoveContent = 'remove_content';
    case RestoreContent = 'restore_content';
    case CloseGroup = 'close_group';
    case ReopenGroup = 'reopen_group';
    case Warn = 'warn';
    case Restrict = 'restrict';
    case Suspend = 'suspend';
    case LiftRestriction = 'lift_restriction';
    case DismissReport = 'dismiss_report';
    case GuidelinesUpdated = 'guidelines_updated';
    case CategoryCreated = 'category_created';
    case CategoryUpdated = 'category_updated';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
