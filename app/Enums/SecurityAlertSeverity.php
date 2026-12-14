<?php

namespace App\Enums;

/** How urgent a security alert is (Phase 19, D4). Admins with `security.view` are told in-app about `high` ones. */
enum SecurityAlertSeverity: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
