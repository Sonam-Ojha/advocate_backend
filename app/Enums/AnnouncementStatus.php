<?php

namespace App\Enums;

/**
 * Stored state of an announcement (Phase 16, group C). What it means today (scheduled, active, ended) is computed from the
 * start and end dates by App\Services\Announcements\Announcements::state().
 */
enum AnnouncementStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
