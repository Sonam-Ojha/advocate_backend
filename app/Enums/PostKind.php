<?php

namespace App\Enums;

/** Kind of community post (Phase 14). */
enum PostKind: string
{
    case Discussion = 'discussion';
    case Question = 'question';
    case Knowledge = 'knowledge';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
