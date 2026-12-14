<?php

namespace App\Enums;

/** Kinds of list entries on a network profile (Phase 13). */
enum ProfileItemKind: string
{
    case PracticeArea = 'practice_area';
    case Court = 'court';
    case Qualification = 'qualification';
    case Language = 'language';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
