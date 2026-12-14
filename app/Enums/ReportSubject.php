<?php

namespace App\Enums;

/** What a report is about (Phase 14). */
enum ReportSubject: string
{
    case Message = 'message';
    case Post = 'post';
    case Comment = 'comment';
    case User = 'user';
    case Group = 'group';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
