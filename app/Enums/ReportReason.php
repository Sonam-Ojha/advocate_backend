<?php

namespace App\Enums;

/** Why something was reported (Phase 14). */
enum ReportReason: string
{
    case Spam = 'spam';
    case Harassment = 'harassment';
    case Confidential = 'confidential';
    case Misinformation = 'misinformation';
    case Inappropriate = 'inappropriate';
    case Other = 'other';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
