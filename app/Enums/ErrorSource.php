<?php

namespace App\Enums;

/** Where an error was captured (Phase 19, D9): the API itself, the website or the mobile app. */
enum ErrorSource: string
{
    case Server = 'server';
    case Web = 'web';
    case App = 'app';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
