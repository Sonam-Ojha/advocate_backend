<?php

namespace App\Enums;

/** What an appeal is about (Phase 16): the appellant's own restriction, or the moderation action that removed their content. */
enum AppealSubject: string
{
    case Restriction = 'restriction';
    case Action = 'action';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
