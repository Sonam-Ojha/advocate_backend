<?php

namespace App\Enums;

/** Triage priority of a support ticket or a feedback item (Phase 16, group C), set by admins. */
enum SupportPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
