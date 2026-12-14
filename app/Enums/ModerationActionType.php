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
    // Phase 16: appeal decisions (the overturn itself is also recorded as lift_restriction / restore_content).
    case AppealUpheld = 'appeal_upheld';
    case AppealOverturned = 'appeal_overturned';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
